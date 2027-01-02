"""Rule-based extractor for timetable HTML (no ML). Instant and exact when the
portal's HTML is available.

The page is expected to hold a grid table: a header row of day names, a first
column of time-slot labels, and lecture cells that may span several slots
(rowspan). Each lecture cell holds lines such as:

    100L-DIPIT, 100L-BSCIT            <- student groups (ignored)
    WMT103-ALGEBRA & MATRICES         <- course code + title
    Dr. JULIUS ADU-NTIM(email)        <- lecturer (email removed)
    BLOCK D 2ND FLOOR HALL A          <- venue -> block + hall

Cells without a course code (e.g. a mid-week service) become warnings.

Usage: python html_parser.py page.html   ->  prints JSON
"""

from __future__ import annotations

import json
import re
import sys
from pathlib import Path

from bs4 import BeautifulSoup, NavigableString, Tag

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "common"))
sys.path.insert(0, str(Path(__file__).resolve().parent))
from ttformat import JSON_KEYS, excluded_warning, normalize_day, normalize_time, sort_key  # noqa: E402

TIME = r"(\d{1,2}[:.]\d{2}\s*(?:[AaPp][Mm])?)"
TIME_RANGE = re.compile(TIME + r"\s*(?:-|–|—|to|TO)\s*" + TIME)
CODE_TITLE = re.compile(r"^([A-Za-z]{2,5}\s?\d{3}[A-Za-z]?)\s*(?:-|–|:)\s*(.+)$")
CODE_ONLY = re.compile(r"^[A-Za-z]{2,5}\s?\d{3}[A-Za-z]?$")
GROUPS = re.compile(r"^(\d{3}[LU](-[\w.]+)?)(\s*,\s*\d{3}[LU](-[\w.]+)?)*,?$")
EMAIL = re.compile(r"\s*\(?\s*[\w.+-]+@[\w-]+(\.[\w-]+)+\s*\)?")
BLOCK_RE = re.compile(r"\b(block\s+[A-Za-z0-9]+)\b", re.I)
VENUE_WORDS = re.compile(r"\b(block|hall|lab|room|floor|theatre|auditorium|studio|chapel|"
                         r"court|complex|annex|library|virtual|online|class|zoom|LH\s*\d+)\b", re.I)
PERSON_TITLES = re.compile(r"^(dr|prof|mr|mrs|ms|miss|rev|sir|madam|engr)\.?\s", re.I)


def cell_lines(td: Tag) -> list[str]:
    """Visible text of a cell split into lines at <br> and block elements."""
    parts, cur = [], []

    def walk(node):
        for ch in node.children:
            if isinstance(ch, NavigableString):
                cur.append(str(ch))
            elif isinstance(ch, Tag):
                if ch.name == "br":
                    parts.append("".join(cur)); cur.clear()
                elif ch.name in ("div", "p", "li", "tr", "table"):
                    parts.append("".join(cur)); cur.clear()
                    walk(ch)
                    parts.append("".join(cur)); cur.clear()
                elif ch.name not in ("script", "style"):
                    walk(ch)

    walk(td)
    parts.append("".join(cur))
    return [re.sub(r"\s+", " ", p).strip() for p in parts if p.strip()]


def build_grid(table: Tag):
    """Expand rowspan/colspan into a grid of (cell, is_origin) per position."""
    grid: dict[tuple[int, int], tuple[Tag, bool]] = {}
    rows = table.find_all("tr")
    for r, tr in enumerate(rows):
        c = 0
        for td in tr.find_all(["td", "th"], recursive=False):
            while (r, c) in grid:
                c += 1
            rs = int(td.get("rowspan", 1) or 1)
            cs = int(td.get("colspan", 1) or 1)
            for dr in range(rs):
                for dc in range(cs):
                    grid[(r + dr, c + dc)] = (td, dr == 0 and dc == 0)
            c += cs
    return grid, len(rows)


def split_venue(text: str) -> tuple[str | None, str | None]:
    m = BLOCK_RE.search(text)
    if not m:
        return None, text.strip() or None
    block = m.group(1)
    hall = (text[: m.start()] + " " + text[m.end():])
    hall = re.sub(r"\s+", " ", hall).strip(" -,–")
    return block, hall or None


def parse_cell(lines: list[str]):
    lines = [ln for ln in lines if ln not in ("---", "-", "--")]
    if not lines:
        return None
    for i, ln in enumerate(lines):
        m = CODE_TITLE.match(ln)
        code_title = None
        if m:
            code_title, rest = (m.group(1), m.group(2).strip()), lines[i + 1:]
        elif CODE_ONLY.match(ln) and i + 1 < len(lines):
            code_title, rest = (ln, lines[i + 1]), lines[i + 2:]
        if code_title:
            rest = [EMAIL.sub("", r).strip() for r in rest]
            rest = [r for r in rest if r]
            is_venue = [bool(VENUE_WORDS.search(r)) and not PERSON_TITLES.match(r) for r in rest]
            lecturer = venue = None
            if len(rest) == 1:
                if is_venue[0]:
                    venue = rest[0]
                else:
                    lecturer = rest[0]
            elif len(rest) >= 2:
                # The portal writes lecturer then venue. Trust the words when they are clear,
                # otherwise fall back to that order.
                a, b = rest[0], rest[1]
                if is_venue[0] and not is_venue[1]:
                    venue, lecturer = a, b
                else:
                    lecturer, venue = a, b
            block, hall = split_venue(venue) if venue else (None, None)
            return {"kind": "lecture", "course_code": code_title[0], "course_title": code_title[1],
                    "lecturer": lecturer or None, "block": block, "hall": hall}
    # No course code: an event such as a service. Its name is the first line that
    # is not a list of student groups.
    name = next((ln for ln in lines if not GROUPS.match(ln.replace(" ", ""))), lines[0])
    return {"kind": "event", "name": name}


def find_timetable(soup: BeautifulSoup):
    best, best_days = None, 0
    for t in soup.find_all("table"):
        first = t.find("tr")
        if not first:
            continue
        days = sum(1 for c in first.find_all(["td", "th"]) if normalize_day(c.get_text(strip=True)))
        if days > best_days:
            best, best_days = t, days
    return best


def parse_timetable_html(html: str) -> dict:
    soup = BeautifulSoup(html, "html.parser")
    table = find_timetable(soup)
    if table is None:
        return {"timetable": [], "warnings": ["No timetable table with day-name headers was found."]}
    grid, n_rows = build_grid(table)
    n_cols = max(c for _, c in grid) + 1
    days = {c: normalize_day(grid[(0, c)][0].get_text(strip=True))
            for c in range(n_cols) if (0, c) in grid}
    times = {}
    for r in range(1, n_rows):
        if (r, 0) in grid:
            m = TIME_RANGE.search(grid[(r, 0)][0].get_text(" ", strip=True))
            if m:
                times[r] = (normalize_time(m.group(1)), normalize_time(m.group(2)))
    entries, warnings = [], []
    seen = set()
    for (r, c), (td, origin) in sorted(grid.items()):
        if r == 0 or c == 0 or not origin or id(td) in seen or not days.get(c):
            continue
        seen.add(id(td))
        info = parse_cell(cell_lines(td))
        if not info:
            continue
        span = int(td.get("rowspan", 1) or 1)
        start = times.get(r, (None, None))[0]
        end = times.get(r + span - 1, (None, None))[1]
        if info["kind"] == "event":
            warnings.append(excluded_warning({"day": days[c], "start_time": start, "end_time": end,
                                              "name": info["name"]}))
            continue
        e = {"day": days[c], "start_time": start, "end_time": end, **info}
        entries.append({k: e.get(k) for k in JSON_KEYS})
    entries.sort(key=sort_key)
    if not entries:
        warnings.append("No identifiable lecture entries were found in the image.")
    return {"timetable": entries, "warnings": warnings}


if __name__ == "__main__":
    print(json.dumps(parse_timetable_html(Path(sys.argv[1]).read_text()), indent=4))
