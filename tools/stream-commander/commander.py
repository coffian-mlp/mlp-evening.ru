#!/usr/bin/env python3
"""Stream commander: слушает чат mlp-evening.ru и исполняет команды владельца
через obs-websocket.

Транспорт: Centrifugo websocket (мгновенный push, основной) с фолбэком на
SSE-поток chat_stream.php (задержка ~2-4 c).

Режим MPC-HC: программа JSON или playlist.txt, перерывы через Media Source.
Кино по умолчанию: Media Source "Кино" + счётчик серий в state.json. Когда серия доигрывает
до конца, демон сам переключает сцену на перерыв и двигает счётчик.

Запуск:
    ~/.local/obs-claude-venv/bin/python3 ~/.local/stream-commander/commander.py

Команды в чате (только от пользователя OWNER_ID, регистр не важен;
обращение — «Лира» и её алиасы, «Клод» поддерживается как legacy):
    Лира, включи кино      -> сцена кино, играет серия по счётчику (resume после паузы)
    Лира, следующая серия  -> счётчик+1, серия с начала
    Лира, предыдущая серия -> счётчик-1, серия с начала
    Лира, включи перерыв   -> пауза кино + сцена перерыва
    Лира, включи начало / конец / ютуб -> соответствующие сцены
"""

import argparse
import glob
import html
import json
import logging
import math
import os
import random
import re
import sys
import threading
import time
from datetime import datetime, timezone
from pathlib import Path

import requests
import obsws_python as obs
from websocket import create_connection

from media import MPC
from program import Item, ProgramState, Show, break_deck, load, stamp

SITE_URL = "https://mlp-evening.ru"
SITE_SSE_URL = SITE_URL + "/chat_stream.php"
CENTRIFUGO_WS_URL = "wss://mlp-evening.ru/connection/websocket"
CENTRIFUGO_CHANNEL = "public:chat"
OWNER_ID = 1  # users.id владельца (coffian)


def _base_dir() -> Path:
    """Рабочая папка демона: state.json, playlist.txt, config.json, лог.
    Переопределяется переменной STREAM_COMMANDER_HOME (удобно при переносе)."""
    env = os.environ.get("STREAM_COMMANDER_HOME")
    if env:
        return Path(env)
    if sys.platform == "win32":
        return Path(os.environ.get("APPDATA", Path.home())) / "stream-commander"
    return Path.home() / ".local/stream-commander"


def _obs_ws_config() -> Path:
    """Конфиг obs-websocket — у каждой ОС свой каталог настроек OBS."""
    if sys.platform == "win32":
        root = Path(os.environ.get("APPDATA", Path.home())) / "obs-studio"
    elif sys.platform == "darwin":
        root = Path.home() / "Library/Application Support/obs-studio"
    else:
        root = Path.home() / ".config/obs-studio"
    return root / "plugin_config/obs-websocket/config.json"


BASE_DIR = _base_dir()
OBS_WS_CONFIG = _obs_ws_config()

# Порядок показа: если есть playlist.txt — берётся он (одна строка = один файл,
# «#» — комментарий); иначе всё содержимое EPISODES_DIR по алфавиту. Плейлист нужен,
# когда порядок не совпадает с сортировкой папки — например, чередование двух сериалов.
PLAYLIST_FILE = BASE_DIR / "playlist.txt"
STATE_FILE = BASE_DIR / "state.json"
LOG_FILE = BASE_DIR / "commander.log"
CONFIG_FILE = BASE_DIR / "config.json"
DEFAULT_EPISODE_IDX = 5
director = None


def configure(cfg):
    global OBS_HOST
    global SCENE_START, SCENE_BREAK, SCENE_MOVIE, SCENE_END, SCENE_YOUTUBE
    global MOVIE_SOURCE, BREAK_SOURCE, BREAK_OVERLAY, EPISODES_DIR, BREAK_DIR
    OBS_HOST = cfg.get("obs_host", "127.0.0.1")
    mpc = cfg.get("player") == "mpc"
    SCENE_START = cfg.get("scene_start", "Начало")
    SCENE_BREAK = cfg.get("scene_break", "Перерыв")
    SCENE_MOVIE = cfg.get("scene_movie", "Сцена 1" if mpc else "Сцена")
    SCENE_END = cfg.get("scene_end", "Конец" if mpc else "end")
    SCENE_YOUTUBE = cfg.get("scene_youtube", "youtube")
    MOVIE_SOURCE = cfg.get("movie_source", "Кино")
    BREAK_SOURCE = cfg.get("break_source", "Перерыв видео")
    BREAK_OVERLAY = cfg.get("break_overlay", "")
    EPISODES_DIR = cfg.get("episodes_dir", "/Volumes/KINGSTON/downloads/Stargate SG-1 S07 DVDrip-AVC (AXN Sci-Fi)")
    BREAK_DIR = cfg.get("breaks_dir", "/Volumes/KINGSTON/downloads/All Songs Warhammer 40k")


configure({})
log = logging.getLogger("commander")
for noisy in ("obsws_python", "baseclient", "reqs", "events", "websocket"):
    logging.getLogger(noisy).setLevel(logging.WARNING)


def obs_config():
    cfg = json.loads(OBS_WS_CONFIG.read_text(encoding="utf-8-sig"))
    return cfg.get("server_port", 4455), cfg["server_password"]


def obs_client():
    port, password = obs_config()
    return obs.ReqClient(host=OBS_HOST, port=port, password=password, timeout=5)


# --- Состояние (счётчик серий) ---

def load_state():
    """Состояние: episode_idx — серия на очереди; pending — её ещё не начинали смотреть
    (счётчик сдвинут автопилотом после конца предыдущей). Дефолт pending=False —
    безопасный: «следующая» ведёт себя как раньше, если состояние правили руками."""
    try:
        st = json.loads(STATE_FILE.read_text())
    except Exception:
        st = {"episode_idx": DEFAULT_EPISODE_IDX}
    st.setdefault("pending", False)
    return st


def save_state(state):
    STATE_FILE.write_text(json.dumps(state))


def episode_list():
    """Порядок показа: playlist.txt (если есть и непуст) либо папка EPISODES_DIR."""
    if PLAYLIST_FILE.exists():
        files = []
        for line in PLAYLIST_FILE.read_text(encoding="utf-8-sig").splitlines():
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            if Path(line).exists():
                files.append(line)
            else:
                log.warning("Плейлист: файла нет, строка пропущена — %s", line)
        if files:
            return files
        log.warning("Плейлист пуст или все файлы отсутствуют — откат на папку %s", EPISODES_DIR)
    files = sorted(glob.glob(glob.escape(EPISODES_DIR) + "/*.mkv"))
    if not files:
        raise RuntimeError(f"в {EPISODES_DIR} не найдено серий")
    return files


def episode_name(path):
    m = re.search(r"S\d+E[\d-]+", Path(path).name)
    return m.group(0) if m else Path(path).name


# --- Действия ---

def set_scene(name):
    cl = obs_client()
    cl.set_current_program_scene(name)
    log.info("OBS: сцена -> %s", name)


def movie_play():
    """Включить кино: серия по счётчику; если она уже заряжена — продолжить с места."""
    cl = obs_client()
    eps = episode_list()
    state = load_state()
    idx = max(0, min(state["episode_idx"], len(eps) - 1))
    target = eps[idx]
    current = cl.get_input_settings(MOVIE_SOURCE).input_settings.get("local_file")
    if current != target:
        global _last_media_load
        _last_media_load = time.time()
        cl.set_input_settings(MOVIE_SOURCE, {"local_file": target}, True)
        log.info("Кино: заряжена %s", episode_name(target))
    else:
        media = cl.get_media_input_status(MOVIE_SOURCE).media_state
        if media == "OBS_MEDIA_STATE_PAUSED":
            action = "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_PLAY"      # с места паузы
        elif media != "OBS_MEDIA_STATE_PLAYING":
            action = "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_RESTART"   # доиграла/стоит — с начала
        else:
            action = None
        if action == "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_RESTART":
            _last_media_load = time.time()  # RESTART тоже может породить ложный ended
        if action:
            cl.trigger_media_input_action(MOVIE_SOURCE, action)
    cl.set_current_program_scene(SCENE_MOVIE)
    if state.get("pending"):
        state["pending"] = False  # серию начали смотреть (MLP-310)
        save_state(state)
    log.info("OBS: кино -> %s (серия %d из %d)", episode_name(target), idx + 1, len(eps))


def movie_shift(delta):
    """Сдвинуть счётчик и включить серию строго с начала.

    MLP-310: если серия на очереди ещё не начиналась (автопилот сдвинул счётчик
    после конца предыдущей), «следующая» НЕ двигает счётчик повторно, а просто
    запускает то, что на очереди — иначе серия перескакивается (случилось в бою
    2026-08-08). «Предыдущая» двигает всегда."""
    eps = episode_list()
    state = load_state()
    if delta > 0 and state.get("pending"):
        log.info("Серия %d ещё не начиналась — «следующая» запускает её, а не перескакивает",
                 state["episode_idx"] + 1)
        movie_play()
        return
    idx = max(0, min(state["episode_idx"] + delta, len(eps) - 1))
    state["episode_idx"] = idx
    state["pending"] = False  # серию начали смотреть
    save_state(state)
    cl = obs_client()
    global _last_media_load
    _last_media_load = time.time()
    cl.set_input_settings(MOVIE_SOURCE, {"local_file": eps[idx]}, True)
    # Явный RESTART: смена файла запускает с нуля сама, но при упоре в границу
    # списка (та же серия) настройки не меняются — без рестарта продолжилось бы с места.
    cl.trigger_media_input_action(MOVIE_SOURCE, "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_RESTART")
    cl.set_current_program_scene(SCENE_MOVIE)
    log.info("OBS: серия %s (%d из %d) с начала", episode_name(eps[idx]), idx + 1, len(eps))


def reshuffle_break_playlist():
    """Свежая тасовка плейлиста перерывов. VLC-shuffle в OBS перемешивает список
    один раз при загрузке настроек, и stop_restart гоняет один и тот же порядок —
    поэтому тасуем сами, а встроенный shuffle держим выключенным."""
    files = sorted(glob.glob(glob.escape(BREAK_DIR) + "/*.mp4"))
    if not files:
        log.warning("Перерывы: в %s нет mp4 — тасовать нечего", BREAK_DIR)
        return
    random.shuffle(files)
    playlist = [{"value": f, "hidden": False, "selected": False} for f in files]
    obs_client().set_input_settings(
        BREAK_SOURCE, {"playlist": playlist, "shuffle": False, "loop": True}, True)
    log.info("Перерывы: плейлист перетасован (%d роликов, первый: %s)",
             len(files), files[0].rsplit("/", 1)[-1][:40])


def notify_site(event, episode=""):
    """Сообщить сайту об автопереключении (MLP-308) — бот прокомментирует в чате.

    Отправка идёт в фоне и с повторами: домашний/отельный интернет иногда роняет
    DNS на десятки секунд (поймано в бою 2026-08-09), и без этого объявление
    перерыва терялось, а сам обработчик события ждал таймаута полминуты.
    Показ от отправки не зависит — теряется в худшем случае только реплика."""
    try:
        token = json.loads(CONFIG_FILE.read_text(encoding="utf-8-sig")).get("stream_token", "")
    except Exception:
        return  # конфига нет — событие просто не отправляем
    if not token:
        return

    def worker():
        for attempt, pause in enumerate((0, 5, 15, 30), start=1):
            if pause:
                time.sleep(pause)
            try:
                r = requests.post(SITE_URL + "/api.php",
                                  data={"action": "stream_event", "event": event, "episode": episode},
                                  headers={"X-Stream-Token": token}, timeout=10)
                log.info("Событие '%s' отправлено на сайт: HTTP %s (попытка %d)",
                         event, r.status_code, attempt)
                return
            except Exception as e:
                log.warning("Событие '%s': попытка %d не удалась (%s)", event, attempt, e)
        log.error("Событие '%s' так и не доставлено — реплика бота потеряна", event)

    threading.Thread(target=worker, daemon=True).start()


def break_scene():
    """Перерыв: поставить кино на паузу и уйти на сцену перерыва."""
    cl = obs_client()
    try:
        cl.trigger_media_input_action(
            MOVIE_SOURCE, "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_PAUSE")
    except Exception:
        pass  # источника может не быть — не критично
    cl.set_current_program_scene(SCENE_BREAK)
    log.info("OBS: перерыв (кино на паузе)")


def movie_pause():
    """Пауза на месте: сцена остаётся, «кино» продолжает с того же кадра."""
    obs_client().trigger_media_input_action(
        MOVIE_SOURCE, "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_PAUSE")
    log.info("OBS: кино на паузе")


# (регулярка, действие, описание) — проверяются по порядку, первое совпадение.
# Пауза и её отмена стоят до «кино»: иначе «поставь кино на паузу» включит кино.
# Формы перечислены явно: «извини за паузу» и «давай без пауз» показ не трогают.
SHOW = r"(кино|фильм|сери[июя]|показ|видео)"
LEAD = r"^[\s—–-]*((ну|а|давай|сделай|поставь|включи|нужна)[\s,]+)*"
TAIL = r"[\s,!.]*(пожалуйста[\s!.]*)?$"
RESUME = (rf"{LEAD}продолж(ай|и|аем)\b([\s,!.]+{SHOW}|{TAIL})"
          r"|\b(сними|снимай|включи|верни|запусти|продолж(ай|и|аем))\b.*\b(с|после)\s+паузы\b"
          r"|\b(сними|убери|отмени)\s+паузу\b")
PAUSE = (rf"{LEAD}пауз[ау]{TAIL}|\bна\s+паузу\b"
         rf"|{LEAD}(стоп|(при)?останови(ть)?){TAIL}|\bстоп[\s,!.]+{SHOW}|\b{SHOW}[\s,!.]+стоп\b"
         rf"|\b(при)?останови(ть)?([\s,]+(пожалуйста|эт[оу]|текущ\w+|наше))*[\s,]+{SHOW}")
COMMANDS = [
    (RESUME, movie_play, "кино"),
    (PAUSE, movie_pause, "пауза"),
    (r"перерыв", break_scene, "перерыв"),
    (r"следующ", lambda: movie_shift(+1), "следующая серия"),
    (r"предыдущ", lambda: movie_shift(-1), "предыдущая серия"),
    (r"кино|фильм|сери[юя]", movie_play, "кино"),
    (r"начал", lambda: set_scene(SCENE_START), "начало"),
    (r"кон(ец|цовк)|финал|энд", lambda: set_scene(SCENE_END), "конец"),
    (r"ютуб|youtube", lambda: set_scene(SCENE_YOUTUBE), "ютуб"),
]

# Обращение к боту: основное имя + алиасы; «клод» — legacy с эпохи «духа машины» (MLP-307)
TRIGGER = re.compile(r"^\s*@?(лирочка|лира|lyra|клод)[\s,:!.]*", re.IGNORECASE)

# Командный глагол — надёжный признак приказа, а не разговора о кино
IMPERATIVE = re.compile(
    r"\b(включ|врубай|врубить|врубл|поставь|переключ|запусти|давай|сделай|верни|"
    r"останов|прекрат|стоп|дальше|next)", re.IGNORECASE)


def looks_like_command(body):
    """Отличает приказ от болтовни: «Лира, кино» — да, «Лира, что думаешь про 18 серию?» — нет.
    Признак приказа: командный глагол ЛИБО короткая телеграфная фраза без вопроса.
    (Ложное срабатывание поймано в бою 2026-08-08: обсуждение серии переключило сцену.)"""
    if IMPERATIVE.search(body):
        return True
    if "?" in body:
        return False
    return len(body.split()) <= 3

STARTED_AT = datetime.now(timezone.utc)


def msg_time(msg):
    raw = msg.get("created_at") or ""
    try:
        return datetime.fromisoformat(raw.replace("Z", "+00:00"))
    except ValueError:
        return None


def handle_message(msg):
    if msg.get("user_id") != OWNER_ID or msg.get("is_deleted"):
        return
    ts = msg_time(msg)
    if ts is None or ts < STARTED_AT:
        return  # сообщение из истории до старта демона — не исполнять
    text = msg.get("raw_message") or msg.get("message") or ""
    text = html.unescape(re.sub(r"<[^>]+>", "", text)).strip()
    m = TRIGGER.match(text)
    if not m:
        return
    body = text[m.end():].lower()
    if not looks_like_command(body):
        log.info("Обращение без приказа (#%s): %r — не команда", msg.get("id"), text[:70])
        return
    for pattern, action, label in COMMANDS:
        if re.search(pattern, body):
            log.info("Команда от %s (#%s): %r -> %s",
                     msg.get("username"), msg.get("id"), text, label)
            try:
                if director is not None:
                    director.command(label)
                else:
                    action()
            except Exception as e:
                log.error("Ошибка исполнения '%s': %s", label, e)
            return
    log.info("Триггер без известной команды (#%s): %r", msg.get("id"), text)


def process_payload(msg, state):
    """Общая обработка сообщения из любого транспорта: дедуп по id + команды."""
    if not (isinstance(msg, dict) and "id" in msg and "user_id" in msg):
        return
    mid = int(msg["id"])
    if mid <= state["last_id"]:
        return
    state["last_id"] = mid
    handle_message(msg)


# --- Автопилот: конец серии -> перерыв, счётчик+1; уход со сцены кино -> пауза ---

_last_scene = None
_last_media_load = 0.0  # время последней зарядки файла: гасит ложный playback_ended


def on_current_program_scene_changed(data):
    """Ушли со сцены кино (командой, мышкой, автопилотом — неважно) -> пауза фильма.
    Иначе Media Source продолжает тикать в фоне и зрители теряют кусок серии."""
    global _last_scene
    new_scene = getattr(data, "scene_name", None)
    prev, _last_scene = _last_scene, new_scene
    if director is not None:
        director.wake.set()
        return
    if prev == SCENE_MOVIE and new_scene != SCENE_MOVIE:
        try:
            obs_client().trigger_media_input_action(
                MOVIE_SOURCE, "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_PAUSE")
            log.info("Автопауза кино: сцена %s -> %s", prev, new_scene)
        except Exception as e:
            log.warning("Автопауза кино не удалась: %s", e)
    if prev == SCENE_BREAK and new_scene != SCENE_BREAK:
        # Ушли с перерыва — тасуем колоду к следующему (сцену никто не видит, глюков нет)
        try:
            reshuffle_break_playlist()
        except Exception as e:
            log.warning("Тасовка перерывов не удалась: %s", e)


def on_media_input_playback_ended(data):
    """Callback obs-websocket: имя функции = имя события."""
    if director is not None:
        if getattr(data, "input_name", None) == BREAK_SOURCE:
            director.wake.set()
        return
    if getattr(data, "input_name", None) != MOVIE_SOURCE:
        return
    # Замена файла (следующая/предыдущая серия) закрывает старый медиафайл и
    # порождает ЛОЖНЫЙ playback_ended — без этого гейта автопилот сдвигал
    # счётчик и уводил на перерыв поверх только что включённой серии (гонка
    # выловлена в бою 2026-08-01 18:59).
    if time.time() - _last_media_load < 3:
        log.info("Игнорирую playback_ended сразу после зарядки файла (ложный)")
        return
    state = load_state()
    state["episode_idx"] = state.get("episode_idx", DEFAULT_EPISODE_IDX) + 1
    state["pending"] = True  # следующая серия на очереди, но ещё не начата (MLP-310)
    save_state(state)
    log.info("Серия доиграла: счётчик -> серия %d, уходим на перерыв", state["episode_idx"] + 1)
    try:
        set_scene(SCENE_BREAK)
    except Exception as e:
        log.error("Не удалось включить перерыв: %s", e)
    # Реплику в чат сочинит бот на сайте — показ от этого не зависит (MLP-308)
    notify_site("episode_ended", str(state["episode_idx"]))


def obs_events_loop():
    """Держит подписку на события OBS; переживает рестарты OBS."""
    while True:
        try:
            port, password = obs_config()
            ecl = obs.EventClient(host=OBS_HOST, port=port, password=password, timeout=5)
            ecl.callback.register([on_media_input_playback_ended, on_current_program_scene_changed])
            global _last_scene
            _last_scene = obs_client().get_scene_list().current_program_scene_name
            log.info("OBS events: подписка активна (конец серии -> перерыв; уход с кино -> пауза); сцена: %s", _last_scene)
            while ecl.base_client.ws.connected:
                time.sleep(5)
            log.warning("OBS events: соединение потеряно")
        except Exception as e:
            log.warning("OBS events недоступны: %s — повтор через 15с", e)
        time.sleep(15)


# --- Транспорт 1: Centrifugo (мгновенный push) ---

def get_guest_token():
    r = requests.get(SITE_URL + "/", timeout=15)
    r.raise_for_status()
    m = re.search(
        r'centrifugo:\s*{\s*url:\s*"[^"]*"\s*,\s*token:\s*"([^"]+)"',
        r.text, re.DOTALL,
    )
    if not m:
        raise RuntimeError("токен Centrifugo не найден на странице (driver=sse?)")
    return m.group(1)


def listen_centrifugo(state):
    token = get_guest_token()
    ws = create_connection(CENTRIFUGO_WS_URL, timeout=15)
    try:
        ws.send(json.dumps({"id": 1, "connect": {"token": token}}))
        reply = json.loads(ws.recv())
        if "connect" not in reply.get("reply", reply) and "connect" not in reply:
            raise RuntimeError(f"connect отклонён: {reply}")
        ws.send(json.dumps({"id": 2, "subscribe": {"channel": CENTRIFUGO_CHANNEL}}))
        log.info("Centrifugo: подписка на %s активна", CENTRIFUGO_CHANNEL)
        ws.settimeout(60)  # сервер пингует каждые ~25с; тишина дольше минуты = обрыв
        while True:
            raw = ws.recv()
            for line in raw.splitlines():
                line = line.strip()
                if not line:
                    continue
                if line == "{}":  # ping -> pong
                    ws.send("{}")
                    continue
                try:
                    frame = json.loads(line)
                except ValueError:
                    continue
                pub = frame.get("push", {}).get("pub")
                if pub:
                    process_payload(pub.get("data"), state)
    finally:
        try:
            ws.close()
        except Exception:
            pass


# --- Транспорт 2: SSE (фолбэк) ---

def listen_sse_once(state):
    """Один цикл SSE-соединения (~50 c), затем возврат к попытке Centrifugo."""
    headers = {"Accept": "text/event-stream"}
    if state["last_id"]:
        headers["Last-Event-ID"] = str(state["last_id"])
    resp = requests.get(SITE_SSE_URL, headers=headers, stream=True, timeout=(10, 90))
    resp.raise_for_status()
    event_data = []
    skip_event = False
    for raw in resp.iter_lines(decode_unicode=True):
        if raw is None or raw.startswith(":"):
            continue
        if raw == "":
            if event_data and not skip_event:
                try:
                    msg = json.loads("\n".join(event_data))
                except ValueError:
                    msg = None
                process_payload(msg, state)
            event_data = []
            skip_event = False
            continue
        if raw.startswith("data:"):
            event_data.append(raw[5:].strip())
        elif raw.startswith("event:") and raw[6:].strip() != "message":
            skip_event = True  # служебное событие (online_count) — игнор


def listen():
    state = {"last_id": 0}
    while True:
        try:
            listen_centrifugo(state)
        except KeyboardInterrupt:
            log.info("Остановка по Ctrl+C")
            return
        except Exception as e:
            log.warning("Centrifugo недоступен: %s — фолбэк на SSE-цикл", e)
        try:
            listen_sse_once(state)
        except KeyboardInterrupt:
            log.info("Остановка по Ctrl+C")
            return
        except Exception as e:
            log.warning("SSE разрыв: %s — пауза 5с", e)
            time.sleep(5)


def run_legacy():
    log.info("Stream commander запущен. OWNER_ID=%s", OWNER_ID)
    try:
        obs_client().get_version()
        log.info("OBS websocket: OK")
    except Exception as e:
        log.warning("OBS недоступен на старте (%s) — команды будут падать, пока OBS не поднимется", e)
    st = load_state()
    if not STATE_FILE.exists():
        save_state(st)
    log.info("Счётчик серий: %d (серия %d)", st["episode_idx"], st["episode_idx"] + 1)
    try:
        if obs_client().get_scene_list().current_program_scene_name != SCENE_BREAK:
            reshuffle_break_playlist()  # свежая колода на старте (если перерыв не в эфире)
    except Exception as e:
        log.warning("Стартовая тасовка перерывов не удалась: %s", e)
    threading.Thread(target=obs_events_loop, daemon=True).start()
    listen()


def check_after_playback():
    if sys.platform != "win32":
        return
    import winreg
    try:
        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, r"Software\MPC-HC\MPC-HC\Settings") as key:
            value, _ = winreg.QueryValueEx(key, "AfterPlayback")
    except OSError as exc:
        log.warning("Не удалось проверить AfterPlayback в MPC-HC: %s", exc)
        return
    if value != 0:
        log.warning("MPC-HC AfterPlayback=%s. Выберите «Ничего не делать» (0), "
                    "иначе демон может пропустить конец серии", value)


class Output:
    """Последовательный доступ к OBS v5 и MPC из команд и автопилота."""
    def __init__(self, cfg):
        self.mpc = MPC(cfg.get("mpc_url", "http://127.0.0.1:13579"))
        self.client = None
        self.cursor = 0
        self.loaded = -math.inf  # время последней загрузки файла в OBS

    @property
    def obs(self):
        if self.client is None:
            self.client = obs_client()
        return self.client

    def scene(self, name):
        self.obs.set_current_program_scene(name)

    def visible(self, item):
        scene = SCENE_MOVIE if item.kind == "episode" else SCENE_BREAK
        return self.obs.get_current_program_scene().current_program_scene_name == scene

    def action(self, name):
        self.obs.trigger_media_input_action(BREAK_SOURCE, "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_" + name)

    def inspect_current(self, item):
        """Опрос при восстановлении не меняет сцену и не запускает воспроизведение."""
        if item.kind == "episode":
            status = self.mpc.status()
            if status.matches(item.path) and status.state in (1, 2) and status.duration > 0:
                return max(0, status.duration - status.position) / 1000
        else:
            settings = self.obs.get_input_settings(BREAK_SOURCE).input_settings
            status = self.obs.get_media_input_status(BREAK_SOURCE)
            if (settings.get("local_file") == item.path and
                    status.media_state in ("OBS_MEDIA_STATE_PLAYING", "OBS_MEDIA_STATE_PAUSED",
                                           "OBS_MEDIA_STATE_ENDED")):
                return max(0, item.seconds - (getattr(status, "media_cursor", 0) or 0) / 1000)
        return None

    def resume_paused(self, item):
        if item.kind == "episode":
            status = self.mpc.status()
            if status.matches(item.path) and status.state == 1 and not status.ended:
                self.mpc.play()
        elif self.obs.get_media_input_status(BREAK_SOURCE).media_state == "OBS_MEDIA_STATE_PAUSED":
            self.action("PLAY")

    def start(self, item, resume=False):
        if item.kind == "episode":
            self.scene(SCENE_MOVIE)
            if resume and self.mpc.status().matches(item.path):
                self.mpc.play()
            else:
                self.mpc.open(item.path)
        elif resume and self.paused_clip(item):
            self.scene(SCENE_BREAK)
            self.action("PLAY")
            self.overlay(item.kind == "break")
        else:
            before = self.position() if resume and self.cursor else 0
            self.obs.set_input_settings(BREAK_SOURCE, {
                "local_file": item.path, "is_local_file": True, "looping": False,
                "restart_on_activate": False, "close_when_inactive": False,
                "clear_on_media_end": False,
            }, True)
            self.scene(SCENE_BREAK)
            self.action("RESTART")
            self.loaded = time.monotonic()
            if resume and self.cursor:
                self.seek(self.cursor, before)
            self.overlay(item.kind == "break")

    def paused_clip(self, item):
        """Ролик ещё открыт и стоит на паузе: RESTART начал бы его сначала."""
        settings = self.obs.get_input_settings(BREAK_SOURCE).input_settings
        return (settings.get("local_file") == item.path and
                self.obs.get_media_input_status(BREAK_SOURCE).media_state
                == "OBS_MEDIA_STATE_PAUSED")

    def position(self):
        return self.obs.get_media_input_status(BREAK_SOURCE).media_cursor or 0

    def seek(self, cursor, before):
        """Перемотка сразу после RESTART теряется: файл ещё не открыт.

        Первые мгновения OBS отдаёт позицию прошлого ролика (before), новая меньше неё.
        У доигравшего ролика before нет: тогда ждём позицию около начала."""
        for _ in range(10):
            time.sleep(0.1)
            position = self.position()
            if 0 < position < (before or 3000):
                break
        self.obs.set_media_input_cursor(BREAK_SOURCE, cursor)

    def reconnect(self):
        """Обновить соединение, если OBS перезапускали, пока показ стоял на паузе."""
        try:
            self.obs.get_current_program_scene()
        except Exception:
            self.client = None

    def overlay(self, shown):
        """Заставка поверх роликов видна только на перерыве.

        Вызывается после запуска ролика: сбой или задержка не сдвигают куранты."""
        if not BREAK_OVERLAY:
            return
        try:
            item = self.obs.get_scene_item_id(SCENE_BREAK, BREAK_OVERLAY).scene_item_id
            self.obs.set_scene_item_enabled(SCENE_BREAK, item, shown)
        except Exception as exc:
            self.client = None
            log.warning("Заставка «%s» не переключена: %s", BREAK_OVERLAY, exc)

    def pause(self, item):
        if item.kind == "episode":
            self.mpc.pause()
        elif item.kind != "wait":
            self.action("PAUSE")
            if item.kind == "clip":
                self.cursor = self.obs.get_media_input_status(BREAK_SOURCE).media_cursor

    def ended(self, item):
        if item.kind == "episode":
            status = self.mpc.status()
            if not status.matches(item.path):
                raise RuntimeError("В MPC-HC открыт другой файл")
            return status.ended
        # Смена local_file тоже генерирует Ended. Подтверждаем его по новому источнику.
        state = self.obs.get_media_input_status(BREAK_SOURCE).media_state
        if state == "OBS_MEDIA_STATE_ERROR":
            raise RuntimeError(f"OBS не открыл {item.path}")
        # Первые десятки миллисекунд после смены файла OBS отдаёт ENDED прошлого ролика.
        return state == "OBS_MEDIA_STATE_ENDED" and time.monotonic() - self.loaded >= 2


class Director:
    def __init__(self, show, start, output, regular=False, notify=None, state_file=None):
        self.notify = notify if notify is not None else notify_site
        self.show, self.start, self.output = show, start, output
        self.regular = regular
        self.lock = threading.Lock()
        self.wake = threading.Event()
        self.active = True
        self.current = self.held = None
        self.manual = None
        self.started = self.remaining = 0
        self.retry_save = False
        self.state = ProgramState(state_file, start, show) if state_file else None
        self.uncertain = False

    def _save(self):
        if not self.state:
            return
        item = self.current
        if not item:
            phase = "done" if self.show.index == len(self.show.items) else "start"
        elif item.kind == "break":
            phase = "break"
        elif self.show.midnight(self.show.index if item.kind == "wait" else self.show.index - 1):
            phase = "midnight"
        else:
            phase = "element"
        queue = self.manual if self.manual is not None else self.show.queue
        break_seconds = item.seconds + sum(i.seconds for i in queue) if phase == "break" else 0
        self.retry_save = True
        self.state.save(self.show, phase=phase, active=self.active, start=self.start,
                        break_seconds=break_seconds,
                        current=item.kind if item else None,
                        clip=item.path if item and item.kind == "break" else None,
                        until=item.at if item and item.kind == "wait" else None,
                        manual=None if self.manual is None else [i.path for i in self.manual],
                        held=bool(self.held), remaining=self.remaining, cursor=self.output.cursor)
        self.retry_save = False

    def boot(self, now):
        if not self.state.file.exists():
            self.output.scene(SCENE_START)
            self._save()
            log.info("Начало программы в %s МСК", stamp(self.start))
            return
        data = self.state.restore(self.show)
        self.current, self.manual = data["item"], data["manual"]
        self.active, self.start = data["active"], data["start"]
        self.held = self.show.items[self.show.index - 1] if data["held"] else None
        self.remaining, self.started = data["remaining"], now
        self.output.cursor = data["cursor"]
        log.info("Восстановление программы: %s, следующий индекс %d", data["phase"], self.show.index)
        if self.current is None or self.current.kind == "wait":
            return
        try:
            left = self.output.inspect_current(self.current)
            if left is not None:
                if self.current.kind != "break":
                    self.remaining = left
                return
        except Exception as exc:
            self.output.client = None
            log.warning("Ошибка проверки воспроизведения: %s", exc)
        self.active = False
        self.uncertain = True
        log.warning("Текущий файл не подтверждён. Ожидание команды «включи кино»")

    def _pause(self, now):
        self.output.pause(self.current)
        if self.current.kind in ("episode", "clip"):
            self.remaining = max(0, self.remaining - (now - self.started))
        self.active = False

    def _play(self, item, now, resume=False):
        self.current = item
        self.active = False
        if item is None:
            self.output.scene(SCENE_END)
            self._save()
            log.info("Программа закончилась")
            return
        if item.kind != "wait":
            if item.kind != "break" and not resume:
                self.remaining = item.seconds
            self.started = now
            self.output.start(item, resume)
        log.info("%s: %s", item.kind, item.title)
        if self.regular and item.kind == "episode":
            save_state({"episode_idx": self.show.index - 1, "pending": False})
        self.active = True
        self._save()

    def _advance(self, now):
        prev = self.current
        if self.manual is not None:
            # После простоя пересчитываем доступное время до запуска каждого ролика.
            budget = self.show.deadline() - now
            if self.held:
                budget -= self.remaining
                if budget < 0:
                    log.warning("Ручной перерыв завершён у якоря, возврат к серии пропущен")
                    self.held = None
            if self.manual and self.manual[0].seconds <= budget:
                self._play(self.show.deck.take(self.manual), now)
                return
            self.manual = None
            if now < self.start:
                self.current = None
                self.output.scene(SCENE_START)
                self._save()
                return
            if self.held:
                item, self.held = self.held, None
                self._play(item, now, resume=True)
                return
        item = self.show.next(now)
        if self.regular and prev and prev.kind == "episode":
            save_state({"episode_idx": self.show.index, "pending": True})
        self._play(item, now)
        if prev and prev.kind == "episode" and item and item.kind == "break":
            self.notify("episode_ended", prev.title)

    def tick(self, now):
        if self.retry_save:
            try:
                self._save()
            except OSError as exc:
                log.error("Не удаётся сохранить позицию программы: %s", exc)
        if not self.active or (now < self.start and self.manual is None):
            return
        item = self.current
        if item:
            if item.kind == "wait":
                if now < item.at:
                    return
            elif not self.output.visible(item):
                self._pause(now)
                self._save()
                log.info("Ручная смена сцены, программа приостановлена")
                return
            elif not self.output.ended(item):
                # После паузы в речи OBS может не прислать Ended до запуска курантов.
                if not (item.kind == "clip" and self.show.index < len(self.show.items)
                        and self.show.items[self.show.index].strike and now >= self.show.deadline()):
                    return
                log.warning("Наступило время курантов, завершение речи")
        self._advance(now)

    def command(self, label):
        with self.lock:
            self.output.reconnect()
            self._command(label, time.time())
            self.wake.set()

    def _command(self, label, now):
        item = self.current
        if label in ("начало", "конец", "ютуб"):
            if self.active and item:
                self._pause(now)
            self.active = label == "начало" and item is None and now < self.start
            self.output.scene({"начало": SCENE_START, "конец": SCENE_END, "ютуб": SCENE_YOUTUBE}[label])
            self._save()
            return
        if self.uncertain:
            if label != "кино":
                log.warning("Для восстановления нужна команда «включи кино»")
                return
            self.uncertain = False
            self.current = self.manual = self.held = None
            self.show.seek(self.show.index)
            self._advance(now)
            return
        if label == "пауза":
            # Ожидание якоря и куранты не останавливаются: «кино» после них ушло бы дальше.
            if self.active and item and item.kind != "wait" and not item.strike:
                self._pause(now)
                self._save()
                log.info("Показ на паузе: %s", item.title)
            else:
                log.info("Пауза сейчас не действует")
            return
        if label == "перерыв":
            if item and item.kind == "break" and self.active:
                return
            remaining = 0
            if item and item.kind in ("episode", "clip"):
                remaining = max(0, self.remaining - (now - self.started)) if self.active else self.remaining
            clips = self.show.manual_break(now, remaining)
            if not clips:
                log.warning("Не помещается ручной перерыв 3–7 мин")
                return
            if item and item.kind in ("episode", "clip"):
                if self.active:
                    self._pause(now)
                self.held = item
            self.show.queue.clear()
            self.manual = clips
            self._advance(now)
            return
        playing = self.held or item
        in_program = playing and playing.kind in ("episode", "clip")
        if label == "кино" and in_program and (not self.active or self.held):
            # Остаток серии не должен съесть речь и куранты.
            late = playing.kind == "episode" and now + self.remaining > self.show.deadline()
            if late:
                log.warning("Остаток «%s» не помещается до %s и пропущен",
                            playing.title, stamp(self.show.deadline()))
            # После остановки владельцем старый курсор курантов больше не синхронен.
            if playing.strike or late or now >= self.show.deadline():
                if self.active and item:
                    self._pause(now)
                self.current = self.held = self.manual = None
                self.show.seek(self.show.index)
                self._advance(now)
                return
        if label == "кино" and in_program and self.active and not self.held:
            self.output.resume_paused(item)
            return
        if self.active and item:
            self._pause(now)
        self.manual = self.held = None
        self.start = min(now, self.start)
        if label == "кино" and in_program:
            self._play(playing, now, resume=True)
            return
        # Индекс уже указывает на следующий элемент, включая автоматический перерыв.
        index = self.show.index
        if label == "предыдущая серия":
            index -= 2 if in_program else 1
        self.show.seek(min(index, len(self.show.items) - 1))
        self.current = None
        self._advance(now)

    def run(self):
        while True:
            delay = 0.2
            with self.lock:
                try:
                    self.tick(time.time())
                except Exception as exc:
                    self.output.client = None
                    log.warning("Автопилот: %s", exc)
                    delay = 1
                if delay < 1 and self.active and self.current and self.current.kind == "wait":
                    delay = min(delay, max(0, self.current.at - time.time()))
            self.wake.wait(delay)
            self.wake.clear()


class VirtualOutput:
    """OBS и MPC без сети. Виртуальные часы переходят прямо к событию EOF."""
    def scene(self, name):
        self.current_scene = name

    def start(self, item, resume=False):
        self.scene(SCENE_MOVIE if item.kind == "episode" else SCENE_BREAK)
        self.end = self.now + item.seconds

    def visible(self, item):
        return self.current_scene == (SCENE_MOVIE if item.kind == "episode" else SCENE_BREAK)

    def ended(self, item):
        return self.now >= self.end


def simulate(show, start):
    output = VirtualOutput()
    output.now = start
    player = Director(show, start, output, notify=lambda *_: None)
    while player.active:
        player.tick(output.now)
        item = player.current
        if item is None:
            break
        yield output.now, item
        output.now = item.at if item.kind == "wait" else output.end


def main():
    global director
    parser = argparse.ArgumentParser()
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--reset-program", action="store_true", help="Сбросить позицию программы и выйти")
    mode.add_argument("--check", action="store_true")
    mode.add_argument("--simulate", action="store_true")
    parser.add_argument("--program", type=Path, help="JSON программы вместо обычного плейлиста")
    args = parser.parse_args()
    state_file = BASE_DIR / "program-state.json"
    if args.reset_program:
        state_file.unlink(missing_ok=True)
        print("Позиция программы сброшена")
        return
    cfg = json.loads(CONFIG_FILE.read_text(encoding="utf-8-sig")) if CONFIG_FILE.exists() else {}
    configure(cfg)
    if cfg.get("player", "obs") not in ("mpc", "obs"):
        raise ValueError("player должен быть obs или mpc")
    file = args.program or (BASE_DIR / cfg["program"] if cfg.get("program") else None)
    if args.check or args.simulate:
        start, show = load(file or BASE_DIR / "program.json", cfg, fake=args.simulate)
        print("МСК       Длит.   Источник  Название")
        for now, item in simulate(show, start):
            minutes, seconds = divmod(round(item.seconds), 60)
            marker = " [якорь]" if item.at is not None and item.kind != "wait" else ""
            print(f"{stamp(now)}  {minutes:02}:{seconds:02}   {item.kind:8}  {item.title}{marker}")
            if args.check and item.path:
                print(" " * 27 + item.path)
        print(stamp(now + item.seconds), " Конец")
        return
    BASE_DIR.mkdir(parents=True, exist_ok=True)
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s",
                        handlers=[logging.FileHandler(LOG_FILE, encoding="utf-8"), logging.StreamHandler(sys.stdout)])
    if cfg.get("player") != "mpc":
        if file:
            raise ValueError("Для программы необходим player=mpc")
        return run_legacy()

    check_after_playback()
    output = Output(cfg)
    if file:
        start, show = load(file, cfg)
        director = Director(show, start, output, state_file=state_file)
        director.boot(time.time())
    else:
        show = Show([Item(path, episode_name(path), "episode", 0) for path in episode_list()],
                    break_deck(BREAK_DIR))
        index = load_state()["episode_idx"] if STATE_FILE.exists() else 0
        show.seek(min(index, len(show.items) - 1))
        director = Director(show, 0, output, regular=True)
        director.active = False
    threading.Thread(target=obs_events_loop, daemon=True).start()
    threading.Thread(target=director.run, daemon=True).start()
    listen()


if __name__ == "__main__":
    try:
        main()
    except (ValueError, KeyError, OSError) as error:
        sys.exit(str(error))
