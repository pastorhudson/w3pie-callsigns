"""Read the club roster from the w3pie.org roster page or a CSV file.

The roster page is a plain HTML table with a heading row. We look for a
"Call" column and name columns ("Last"/"First", or "Name"), and keep every
other column as it is so the updated roster can be written back out.
"""

import csv
import io
import re
from dataclasses import dataclass, field
from html.parser import HTMLParser

CALL_HEADINGS = ("call", "call sign", "callsign")
CLASS_HEADINGS = ("category", "class", "license class", "license")
GMRS_HEADINGS = ("gmrs", "gmrs call", "gmrs call sign", "gmrs callsign")


@dataclass
class Member:
    row: int
    columns: dict = field(default_factory=dict)  # heading -> text, in page order
    call_col: str = ""
    class_col: str = ""
    last_col: str = ""
    first_col: str = ""
    name_col: str = ""
    gmrs_col: str = ""

    @property
    def call(self):
        return "".join(self.columns.get(self.call_col, "").split()).upper()

    @property
    def gmrs(self):
        return "".join(self.columns.get(self.gmrs_col, "").split()).upper() if self.gmrs_col else ""

    @property
    def category(self):
        return self.columns.get(self.class_col, "").strip() if self.class_col else ""

    @property
    def last(self):
        if self.last_col:
            return self.columns.get(self.last_col, "").strip()
        parts = self.columns.get(self.name_col, "").split()
        return parts[-1] if parts else ""

    @property
    def first(self):
        if self.first_col:
            return self.columns.get(self.first_col, "").strip()
        parts = self.columns.get(self.name_col, "").split()
        return " ".join(parts[:-1])

    @property
    def name(self):
        return " ".join(p for p in (self.first, self.last) if p)

    @property
    def key(self):
        """Stable id for a member that doesn't depend on their call sign."""
        return f"{norm(self.last)}|{norm(self.first)}"


def norm(text):
    return re.sub(r"[^a-z0-9]", "", (text or "").lower())


class _TableParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.tables = []  # list of tables; table = list of rows; row = list of cells
        self._depth = 0
        self._row = None
        self._cell = None

    def handle_starttag(self, tag, attrs):
        if tag == "table":
            self._depth += 1
            if self._depth == 1:
                self.tables.append([])
        elif self._depth == 1 and tag == "tr":
            self._row = []
        elif self._depth == 1 and tag in ("td", "th") and self._row is not None:
            self._cell = []
        elif tag == "br" and self._cell is not None:
            self._cell.append(" ")

    def handle_endtag(self, tag):
        if tag == "table":
            self._depth = max(0, self._depth - 1)
        elif self._depth == 1 and tag in ("td", "th") and self._cell is not None:
            self._row.append(" ".join("".join(self._cell).split()))
            self._cell = None
        elif self._depth == 1 and tag == "tr" and self._row is not None:
            if self._row:
                self.tables[-1].append(self._row)
            self._row = None

    def handle_data(self, data):
        if self._cell is not None:
            self._cell.append(data)


def _pick(headings, wanted):
    for h in headings:
        if h.strip().lower() in wanted:
            return h
    return ""


def from_rows(rows):
    """Build members from a heading row plus data rows."""
    if not rows:
        return [], []
    headings = []
    for i, h in enumerate(rows[0]):
        h = h.strip() or f"Column {i + 1}"
        while h in headings:
            h += " "
        headings.append(h)
    call_col = _pick(headings, CALL_HEADINGS)
    if not call_col:
        return [], headings
    class_col = _pick(headings, CLASS_HEADINGS)
    last_col = _pick(headings, ("last", "last name", "surname"))
    first_col = _pick(headings, ("first", "first name"))
    name_col = _pick(headings, ("name", "full name"))
    gmrs_col = _pick(headings, GMRS_HEADINGS)
    members = []
    for n, cells in enumerate(rows[1:], start=1):
        if not any(c.strip() for c in cells):
            continue
        cells = list(cells) + [""] * (len(headings) - len(cells))
        members.append(
            Member(
                row=n,
                columns=dict(zip(headings, cells)),
                call_col=call_col,
                class_col=class_col,
                last_col=last_col,
                first_col=first_col,
                name_col=name_col,
                gmrs_col=gmrs_col,
            )
        )
    return members, headings


def from_html(html):
    """Members from the first table on the page that has a Call column."""
    parser = _TableParser()
    parser.feed(html)
    for table in parser.tables:
        members, headings = from_rows(table)
        if members:
            return members, headings
    return [], []


def from_csv(text):
    rows = [r for r in csv.reader(io.StringIO(text))]
    return from_rows(rows)
