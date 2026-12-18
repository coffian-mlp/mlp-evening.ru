"""Локальный веб-интерфейс MPC-HC и чтение длительности из контейнеров."""
import math
import re
import struct
import time
from dataclasses import dataclass
from pathlib import Path, PureWindowsPath
from urllib.parse import quote, urlencode

import requests


@dataclass(frozen=True)
class Status:
    path: str
    state: int
    position: int
    duration: int

    @property
    def ended(self):
        # After Playback = Do nothing. GraphEventComplete ставит граф на паузу.
        return (self.state == 1 and self.duration > 0 and self.position > 0
                and self.position >= self.duration - 500)

    def matches(self, path):
        return PureWindowsPath(self.path) == PureWindowsPath(path)


def variables(page):
    fields = dict(re.findall(r'<p\s+id=["\'](\w+)["\']>(.*?)</p>', page, re.I | re.S))
    try:
        return Status(fields["filepath"], int(fields["state"]),
                      int(fields["position"]), int(fields["duration"]))
    except (KeyError, ValueError) as exc:
        raise ValueError("Некорректный ответ MPC-HC /variables.html") from exc


class MPC:
    def __init__(self, url="http://127.0.0.1:13579"):
        self.url = url.rstrip("/")
        self.http = requests.Session()
        self.http.trust_env = False

    def get(self, page, **params):
        url = self.url + "/" + page + ".html"
        if params:
            url += "?" + urlencode(params, quote_via=quote)
        response = self.http.get(url, timeout=3, allow_redirects=False)
        response.raise_for_status()
        return response.content

    def status(self):
        return variables(self.get("variables").decode("utf-8"))

    def open(self, path):
        self.get("browser", path=str(path), focus="no")
        limit = time.monotonic() + 10
        while time.monotonic() < limit:
            current = self.status()
            if current.matches(path) and current.duration > 0 and not current.ended:
                if current.state != 2:
                    self.play()
                return
            time.sleep(0.1)
        raise RuntimeError(f"MPC-HC не открыл {path}")

    def play(self):
        self.get("command", wm_command=887)

    def pause(self):
        self.get("command", wm_command=888)

    def stop(self):
        self.get("command", wm_command=890)


def _read(f, n):
    data = f.read(n)
    if len(data) != n:
        raise ValueError("Неполный заголовок")
    return data


def _uint(f, n, order="big"):
    return int.from_bytes(_read(f, n), order)


def _vint(f, identifier=False):
    first = _uint(f, 1)
    if not first:
        raise ValueError("Неверный EBML VINT")
    extra = 8 - first.bit_length()
    if not identifier:
        first ^= 128 >> extra
    value = (first << (8 * extra)) | _uint(f, extra)
    if not identifier and value == (1 << (7 * (extra + 1))) - 1:
        return None  # EBML unknown size
    return value


def _mkv(f, end):
    # EBML Segment → Info → TimestampScale (нс, по умолчанию 1 мс), Duration.
    scale, ticks = 1000000, 0
    while f.tell() < end:
        key, size = _vint(f, True), _vint(f)
        if size is None:
            if key != 0x18538067:
                raise ValueError("Неизвестный размер EBML")
            continue
        if key in (0x18538067, 0x1549A966):
            end = min(end, f.tell() + size)
        elif key == 0x2AD7B1 and size <= 8:
            scale = _uint(f, size)
        elif key == 0x4489 and size in (4, 8):
            ticks, = struct.unpack(">f" if size == 4 else ">d", _read(f, size))
        else:
            f.seek(size, 1)
    return scale * ticks / 1e9


def _mp4(f, end):
    while f.tell() < end:
        start = f.tell()
        size, key = _uint(f, 4), _read(f, 4)
        if size == 1:
            size = _uint(f, 8)
        stop = start + size if size else end
        if not f.tell() <= stop <= end:
            break
        if key == b"moov":
            end = stop
        elif key == b"mvhd":
            version = _uint(f, 1)
            width = 8 if version == 1 else 4
            f.seek(3 + 2 * width, 1)
            scale, ticks = _uint(f, 4), _uint(f, width)
            if scale and ticks != (1 << (8 * width)) - 1:
                return ticks / scale
            break
        else:
            f.seek(stop)
    return 0


def _avi(f):
    # AVI Main Header лежит в первом LIST hdrl.
    f.seek(12)
    while f.tell() < 1048576:
        key, size = _read(f, 4), _uint(f, 4, "little")
        if key == b"LIST" and size >= 4:
            if _read(f, 4) == b"hdrl":
                continue
            size -= 4
        if key == b"avih" and size >= 20:
            micros, _, _, _, frames = struct.unpack("<5I", _read(f, 20))
            return micros * frames / 1e6
        f.seek(size + size % 2, 1)
    return 0


FORMATS = {".mkv", ".webm", ".mp4", ".m4v", ".mov", ".avi"}


def duration(path):
    path = Path(path)
    end = path.stat().st_size
    with path.open("rb") as f:
        signature = _read(f, 4)
        f.seek(0)
        if signature == b"\x1aE\xdf\xa3":
            seconds = _mkv(f, end)
        elif signature == b"RIFF":
            seconds = _avi(f)
        else:
            seconds = _mp4(f, end)
    if not math.isfinite(seconds) or seconds < 0.001:
        raise ValueError("Не удалось прочитать длительность")
    return round(seconds, 3)
