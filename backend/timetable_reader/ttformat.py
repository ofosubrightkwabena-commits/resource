"""Shared conversion between the model's compact output and the API's JSON.

The model is trained to emit one line per item instead of verbose JSON, which
cuts generated tokens by more than half (important on a CPU-only host):

    Monday|09:30|12:25|WMT103|ALGEBRA & MATRICES|Dr. JULIUS ADU-NTIM|BLOCK D|2ND FLOOR HALL A
    EXCLUDED|Wednesday|10:30|11:25|WISCONSIN MID-WEEK SERVICE

Lecture line fields: day|start|end|course_code|course_title|lecturer|block|hall
An empty field means the information is missing from the image (JSON null).
EXCLUDED lines record non-lecture events (services, meetings) and become warnings.
A timetable with nothing on it is the single line NONE.
"""

from __future__ import annotations

import json
import re

FIELDS = ["day", "start_time", "end_time", "course_code", "course_title",
          "lecturer", "block", "hall"]
JSON_KEYS = ["block", "hall", "day", "start_time", "end_time", "course_code",
             "course_title", "lecturer"]
DAYS = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"]
DAY_ORDER = {d: i for i, d in enumerate(DAYS)}
NONE_LINE = "NONE"
EXCLUDED = "EXCLUDED"

PROMPT = (
    "Extract every lecture from this timetable. Output one line per lecture as "
    "day|start|end|course_code|course_title|lecturer|block|hall using 24-hour HH:MM "
    "times and full day names; leave a field empty if it is not shown. Output "
    "EXCLUDED|day|start|end|name for non-lecture events, and NONE if there are no lectures."
)

_TIME_RE = re.compile(r"^\s*(\d{1,2})[:.](\d{2})\s*([AaPp][Mm])?\s*$")
_DAY_ALIASES = {d[:3].lower(): d for d in DAYS}
_DAY_ALIASES.update({"tue": "Tuesday", "tues": "Tuesday", "wed": "Wednesday",
                     "thu": "Thursday", "thur": "Thursday", "thurs": "Thursday"})


def _clean(s: str) -> str:
    return s.replace("|", "/").replace("\n", " ").strip()


def normalize_day(s: str) -> str | None:
    if not s:
        return None
    key = s.strip().lower().rstrip(".")
    for d in DAYS:
        if key == d.lower():
            return d
    return _DAY_ALIASES.get(key) or _DAY_ALIASES.get(key[:3])


def normalize_time(s: str) -> str | None:
    if not s:
        return None
    m = _TIME_RE.match(s)
    if not m:
        return None
    h, mnt, ampm = int(m.group(1)), int(m.group(2)), m.group(3)
    if ampm:
        ampm = ampm.lower()
        if ampm == "pm" and h != 12:
            h += 12
        if ampm == "am" and h == 12:
            h = 0
    if h > 23 or mnt > 59:
        return None
    return f"{h:02d}:{mnt:02d}"


def sort_key(e: dict):
    return (DAY_ORDER.get(e.get("day") or "", 99), e.get("start_time") or "99:99",
            e.get("course_code") or "")


def to_compact(entries: list[dict], excluded: list[dict]) -> str:
    """Gold labels -> the text the model is trained to produce."""
    rows = []
    for e in sorted(entries, key=sort_key):
        rows.append((sort_key(e), "|".join(_clean(e.get(f) or "") for f in FIELDS)))
    for x in excluded:
        k = (DAY_ORDER.get(x["day"], 99), x["start_time"], "")
        rows.append((k, "|".join([EXCLUDED, x["day"], x["start_time"], x["end_time"],
                                  _clean(x["name"])])))
    if not rows:
        return NONE_LINE
    rows.sort(key=lambda r: r[0])
    return "\n".join(r[1] for r in rows)


def excluded_warning(x: dict) -> str:
    return (f"Excluded non-lecture entry '{x['name']}' on {x['day']} "
            f"{x['start_time']}-{x['end_time']}.")


COURSE_CODE = re.compile(r"^[A-Za-z]{2,5} ?\d{3}[A-Za-z]?$")


def from_compact(text: str) -> dict:
    """Model output -> the API's JSON structure. Tolerant of minor noise."""
    timetable, warnings = [], []
    lines = [ln.strip() for ln in (text or "").strip().splitlines() if ln.strip()]
    if not lines or (len(lines) == 1 and lines[0].upper() == NONE_LINE):
        return {"timetable": [], "warnings": [
            "No identifiable lecture entries were found in the image."]}
    for ln in lines:
        parts = [p.strip() for p in ln.split("|")]
        excluded = parts[0].upper() == EXCLUDED and len(parts) >= 5
        if excluded and len(parts) == len(FIELDS) + 1 and COURSE_CODE.match(parts[4]) and parts[5]:
            # A full lecture line marked EXCLUDED (events never have a course code): keep it as a lecture.
            parts, excluded = parts[1:], False
        elif (not excluded and len(parts) >= 4 and normalize_day(parts[0])
              and not COURSE_CODE.match(parts[3]) and " " in parts[3]
              and not any(parts[4:6])):
            # An event written without the EXCLUDED prefix, e.g. "Wednesday|10:30|11:25|MID-WEEK SERVICE|||HALL".
            parts, excluded = [EXCLUDED] + parts, True
        if (not excluded and len(parts) > len(FIELDS) and normalize_day(parts[0])
                and not COURSE_CODE.match(parts[3])):
            # Stray text (e.g. a student group) before the course code: drop it if that fixes the line.
            extra = len(parts) - len(FIELDS)
            if COURSE_CODE.match(parts[3 + extra]):
                parts = parts[:3] + parts[3 + extra:]
        if excluded:
            day = normalize_day(parts[1]) or parts[1]
            warnings.append(excluded_warning({
                "day": day, "start_time": normalize_time(parts[2]) or parts[2],
                "end_time": normalize_time(parts[3]) or parts[3],
                "name": parts[4] if len(parts) > 5 and parts[4] else "|".join(parts[4:])}))
            continue
        if len(parts) != len(FIELDS):
            warnings.append(f"Could not parse model output line: {ln}")
            continue
        e = dict(zip(FIELDS, (p or None for p in parts)))
        day = normalize_day(e["day"] or "")
        if e["day"] and not day:
            warnings.append(f"Unrecognised day '{e['day']}' in line: {ln}")
        e["day"] = day or e["day"]
        for t in ("start_time", "end_time"):
            if e[t]:
                nt = normalize_time(e[t])
                if not nt:
                    warnings.append(f"Unrecognised time '{e[t]}' in line: {ln}")
                e[t] = nt or e[t]
        timetable.append({k: e[k] for k in JSON_KEYS})
    if not timetable:
        warnings.append("No identifiable lecture entries were found in the image.")
    timetable.sort(key=sort_key)
    return {"timetable": timetable, "warnings": warnings}


if __name__ == "__main__":
    import sys
    print(json.dumps(from_compact(sys.stdin.read()), indent=4))
