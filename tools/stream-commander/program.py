"""Расписание МСК. Планировщик вызывается после фактического конца каждого файла."""
import copy
import hashlib
import json
import logging
import math
import os
import tempfile
from dataclasses import asdict, dataclass
from datetime import datetime, timedelta, timezone
from pathlib import Path

from media import FORMATS, duration

MSK = timezone(timedelta(hours=3))
log = logging.getLogger("commander")
MIN, TARGET, MAX = 180, 300, 420


def clock(value):
    dt = datetime.fromisoformat(value)
    if dt.tzinfo is not None:
        raise ValueError("Задайте местное время МСК без суффикса часового пояса")
    return dt.replace(tzinfo=MSK).timestamp()


def stamp(timestamp):
    return datetime.fromtimestamp(timestamp, MSK).strftime("%H:%M:%S")


@dataclass(frozen=True)
class Item:
    path: str
    title: str
    kind: str
    seconds: float
    no_break: bool = False
    optional: bool = False
    at: float | None = None
    strike: bool = False


class Deck:
    """Чередуем категории. Для каждой храним остаток текущего круга."""
    def __init__(self, groups):
        self.groups = tuple(tuple(g) for g in groups if g)
        self.remaining = list(self.groups)
        self.turn = 0
        self.played = []

    def forecast(self, count, budget):
        """Проверить остаток колоды сначала для средней цели, затем для минимума."""
        for minimum in (False, True):
            preview = copy.copy(self)
            left = budget
            first = None
            for n in range(count, 0, -1):
                target = MIN if minimum else max(MIN, min(MAX, left / n))
                batch = preview.pick(target, high=min(MAX, left - MIN * (n - 1)))
                if not batch:
                    break
                length = sum(x.seconds for x in batch)
                if first is None:
                    first = length
                left -= length
            else:
                return first
        return None

    def plan(self, target, low=MIN, high=MAX):
        return copy.copy(self).pick(target, low, high)

    def take(self, queue):
        # Ручное окончание перерыва не должно списать оставшиеся ролики.
        item = queue.pop(0)
        self.played.append(item.path)
        idx = self.turn
        pool = self.remaining[idx] or self.groups[idx]
        self.remaining[idx] = tuple(x for x in pool if x != item)
        self.turn = (idx + 1) % len(self.groups)
        return item

    def pick(self, target, low=MIN, high=MAX):
        if not self.groups or high < low:
            return []
        # Один вариант на секунду суммы. Поиск ограничен длиной перерыва.
        variants = [(0, [], self.remaining)]
        best, score = None, math.inf
        while variants:
            following = {}
            for total, chosen, pools in variants:
                idx = (self.turn + len(chosen)) % len(pools)
                pool = pools[idx] or self.groups[idx]
                for item in pool:
                    length = round(total + item.seconds, 3)
                    if length > high:
                        continue
                    distance = abs(length - target)
                    candidate = low <= length and distance < score
                    key = round(length)
                    extend = length < target and key not in following
                    if not candidate and not extend:
                        continue
                    rest = pools.copy()
                    rest[idx] = tuple(x for x in pool if x != item)
                    sequence = chosen + [item]
                    if candidate:
                        best, score = (sequence, rest), distance
                    if extend:
                        following[key] = (length, sequence, rest)
            if not score:
                break
            variants = following.values()
        if best is None:
            return []
        chosen, self.remaining = best
        self.turn = (self.turn + len(chosen)) % len(self.groups)
        return chosen


def break_deck(folder):
    groups = []
    for category in sorted(Path(folder).iterdir()):
        if category.is_dir():
            group = []
            for path in sorted(category.iterdir()):
                if path.suffix.lower() in FORMATS and not path.name.startswith("."):
                    seconds = duration(path)
                    if not 1 <= seconds <= MAX:
                        raise ValueError(f"Ролик вне диапазона 1–420 с: {path}")
                    group.append(Item(str(path), path.stem, "break", seconds))
            groups.append(group)
    if not groups:
        raise ValueError(f"Нет роликов в подпапках {folder}")
    return Deck(groups)


class Show:
    def __init__(self, items, deck):
        self.items = list(items)
        self.deck = deck
        self.index = 0
        self.queue = []
        self.due = False

    def seek(self, index):
        self.index = max(0, min(index, len(self.items)))
        self.queue.clear()
        self.due = False

    def deadline(self):
        return next((i.at for i in self.items[self.index:] if i.at is not None), math.inf)

    def manual_break(self, now, remaining):
        return self.deck.plan(TARGET, high=min(MAX, self.deadline() - now - remaining))

    def _defer(self, index, anchor):
        # Вставить за всем блоком, включая гимн после курантов.
        end = anchor + 1
        if end < len(self.items) and self.items[end].strike:
            end = min(end + 2, len(self.items))
        item = self.items.pop(index)
        self.items.insert(end - 1, item)
        log.warning("Перенос за якорь: %s", item.title)

    def _plan(self, now):
        while True:
            anchor = next((i for i in range(self.index, len(self.items))
                           if self.items[i].at is not None), len(self.items))
            if anchor == len(self.items):
                return None, TARGET, MAX
            before = self.items[self.index:anchor]
            deadline = self.items[anchor].at
            count = int(self.due) + sum(not i.no_break for i in before)
            spare = deadline - now - sum(i.seconds for i in before)
            goal = self.deck.forecast(count, spare) if self.due and spare >= count * MIN else None
            if spare < count * MIN or (self.due and goal is None):
                optional = next((j for j, i in enumerate(before) if i.optional), None)
                if optional is not None:
                    self._defer(self.index + optional, anchor)
                    continue
                if before and now + before[0].seconds > deadline:
                    log.warning("До якоря %s не помещается %s", stamp(deadline), before[0].title)
                    # Сохраняем порядок остатка программы, включая части одной серии.
                    for index in range(anchor - 1, self.index - 1, -1):
                        self._defer(index, index + 1)
                    continue
            if not count:
                return deadline, TARGET, MAX
            limit = min(MAX, spare - MIN * (count - 1))
            return deadline, goal or max(MIN, min(MAX, spare / count)), limit

    def midnight(self, index):
        """Речь, куранты и гимн определяются относительно элемента с ударом."""
        return any(self.items[j].strike for j in range(max(0, index - 1), min(len(self.items), index + 2)))

    def skip_expired(self, now):
        # После простоя нельзя повторять удар или выдавать прошедший блок целиком.
        while self.index < len(self.items):
            item = self.items[self.index]
            prev = self.items[self.index - 1] if self.index else None
            if item.strike and now > item.at + 1:
                log.warning("Момент запуска курантов пропущен")
            elif prev and prev.strike and item.kind == "clip":
                anthem_at = prev.at + prev.seconds
                if now < anthem_at - 0.001:
                    return Item("", "Ожидание гимна", "wait", anthem_at - now, at=anthem_at)
                if now < anthem_at + item.seconds:
                    break
                log.warning("Время гимна истекло")
            else:
                break
            self.seek(self.index + 1)

    def next(self, now):
        wait = self.skip_expired(now)
        if wait:
            return wait
        if self.index >= len(self.items):
            return None
        deadline, target, limit = self._plan(now)
        if self.queue:
            if deadline is None or now + self.queue[0].seconds <= deadline:
                return self.deck.take(self.queue)
            self.queue.clear()
        item = self.items[self.index]
        if self.due:
            self.due = False
            self.queue = self.deck.plan(target, high=limit)
            if self.queue:
                return self.deck.take(self.queue)
            log.warning("Нет целого перерыва до %s, перерыв пропущен", item.title)
        if item.at is not None:
            gap = item.at - now
            if gap > 0.001:
                if not item.strike and gap >= 1:
                    self.queue = self.deck.plan(min(MAX, gap), low=1, high=min(MAX, gap))
                    if self.queue:
                        return self.deck.take(self.queue)
                return Item("", "Ожидание " + stamp(item.at), "wait", gap, at=item.at)
            if (self.index + 1 < len(self.items) and self.items[self.index + 1].strike
                    and now + item.seconds > self.items[self.index + 1].at):
                log.warning("Нет времени до курантов: %s пропущено", item.title)
                self.index += 1
                return self.next(now)
            if gap < -1:
                log.warning("Опоздание к %s на %.1f с", item.title, -gap)
        self.index += 1
        self.due = not item.no_break and self.index < len(self.items)
        return item


def load(file, cfg, fake=False):
    data = json.loads(file.read_text(encoding="utf-8-sig"))
    delay = float(cfg.get("stream_delay_seconds", 9))
    if not math.isfinite(delay) or delay < 0:
        raise ValueError("Неверная задержка эфира")
    start = clock(data["start"])
    items, errors = [], []
    previous = start
    for row in data["items"]:
        path, title, kind = row["path"], row["title"], row["kind"]
        if not path or not title or kind not in ("episode", "clip"):
            raise ValueError(f"Некорректный элемент: {title}")
        try:
            seconds = float(row["seconds"]) if fake else duration(path)
            if not math.isfinite(seconds) or seconds <= 0:
                raise ValueError("Неверная длительность")
        except (ValueError, OSError) as exc:
            errors.append(f"{title} ({path}): {exc}")
            continue
        at = clock(row["at"]) if "at" in row else None
        strike = "strike_at" in row
        if strike:
            offset = float(row["strike_offset"])
            if not 0 <= offset < seconds or kind != "clip" or at is not None:
                raise ValueError("Некорректный момент удара")
            at = clock(row["strike_at"]) - offset - delay
        if at is not None:
            if at < previous or row.get("optional"):
                raise ValueError(f"Некорректный якорь: {title}")
            previous = at
        items.append(Item(path, title, kind, seconds, row.get("no_break", False),
                          row.get("optional", False), at, strike))
    if errors:
        raise ValueError("\n".join(errors))
    for prev, item in zip(items, items[1:]):
        if item.strike and prev.at is not None and prev.at + prev.seconds > item.at:
            raise ValueError(f"{prev.title} не помещается до удара с учётом задержки")
    if not items:
        raise ValueError("Программа пуста")
    if fake:
        deck = Deck([[Item(f"{name}/{j}", name, "break", s) for j, s in enumerate(group)]
                     for name, group in data["simulation_breaks"].items()])
        if any(not 1 <= i.seconds <= MAX for g in deck.groups for i in g):
            raise ValueError("Неверная длительность тестового ролика")
    else:
        deck = break_deck(cfg["breaks_dir"])
    if not deck.plan(TARGET):
        raise ValueError("Не удаётся собрать перерыв 3–7 мин из роликов")
    return start, Show(items, deck)


def _digest(data):
    raw = json.dumps(data, default=asdict, sort_keys=True).encode()
    return hashlib.sha256(raw).hexdigest()


class ProgramState:
    """Индексы относятся к исходной программе. Пути берутся только из проверенных файлов."""
    def __init__(self, file, start, show):
        self.file = file
        self.original = tuple(show.items)
        self.ids = {id(item): i for i, item in enumerate(self.original)}
        self.clips = {c.path: c for group in show.deck.groups for c in group}
        self.signature = _digest([start, self.original, show.deck.groups])

    def save(self, show, **state):
        deck = show.deck
        state.update(signature=self.signature, order=[self.ids[id(i)] for i in show.items],
                     index=show.index, due=show.due, turn=deck.turn,
                     played=deck.played, queue=[c.path for c in show.queue],
                     unused=[[c.path for c in pool] for pool in deck.remaining])
        state["checksum"] = _digest(state)
        tmp = tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", delete=False,
                                          dir=self.file.parent, prefix=self.file.name + ".")
        try:
            with tmp:
                json.dump(state, tmp, ensure_ascii=False)
                tmp.flush()
                os.fsync(tmp.fileno())
            os.replace(tmp.name, self.file)
        finally:
            Path(tmp.name).unlink(missing_ok=True)

    def restore(self, show):
        try:
            data = json.loads(self.file.read_text(encoding="utf-8"))
            if data.pop("checksum") != _digest(data) or data["signature"] != self.signature:
                raise ValueError("Контрольная сумма не совпадает")
            if sorted(data["order"]) != list(range(len(self.original))):
                raise ValueError("Порядок элементов повреждён")
            show.items = [self.original[i] for i in data["order"]]
            show.index, show.due = data["index"], data["due"]
            show.queue = [self.clips[path] for path in data["queue"]]
            show.deck.turn = data["turn"]
            show.deck.played = data["played"]
            show.deck.remaining = [tuple(self.clips[p] for p in pool) for pool in data["unused"]]
            if data["manual"] is not None:
                data["manual"] = [self.clips[path] for path in data["manual"]]
            if data["current"] == "break":
                data["item"] = self.clips[data["clip"]]
            elif data["current"] == "wait":
                data["item"] = Item("", "Ожидание", "wait", 0, at=data["until"])
            elif data["current"]:
                data["item"] = show.items[show.index - 1]
            else:
                data["item"] = None
            return data
        except (KeyError, TypeError, ValueError, IndexError, AttributeError) as exc:
            raise ValueError("Состояние повреждено или программа изменена. "
                             "Проверьте файлы перед --reset-program") from exc
