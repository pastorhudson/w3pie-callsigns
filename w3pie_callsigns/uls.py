"""Read the FCC ULS amateur license file (l_amat.zip).

The weekly complete file holds one pipe-delimited .dat file per record type.
We only need three of them:

* HD.dat: license header (call sign, status, grant and expiry dates)
* EN.dat: entity (licensee name and FRN)
* AM.dat: amateur details (operator class, previous call sign)

Every record carries a "unique system identifier" (USI) that ties the
HD, EN and AM rows of one license together. A licensee keeps the same FRN
(FCC Registration Number) when they get a new call sign, so the FRN is how
we follow a member from an old call to a new one.

The file is large (about 1.5 million licenses), so it is streamed and only
the rows that matter to the roster are kept.
"""

import io
import zipfile
from dataclasses import dataclass, field

# Field positions (0-based) from the FCC ULS public access file definitions.
HD_USI, HD_CALL, HD_STATUS, HD_SERVICE, HD_GRANT, HD_EXPIRE, HD_CANCEL = 1, 4, 5, 6, 7, 8, 9
EN_USI, EN_CALL, EN_TYPE, EN_NAME, EN_FIRST, EN_MI, EN_LAST, EN_SUFFIX = 1, 4, 5, 7, 8, 9, 10, 11
EN_FRN = 22
AM_USI, AM_CALL, AM_CLASS, AM_PREV_CALL, AM_PREV_CLASS = 1, 4, 5, 15, 16

# Fewest field separators a complete record has; shorter lines are joined
# with the next one (a few records hold a line break inside a field).
MIN_PIPES = {"HD": 9, "EN": 22, "AM": 16}

CLASS_NAMES = {
    "T": "Technician",
    "G": "General",
    "E": "Extra",
    "A": "Advanced",
    "N": "Novice",
    "P": "Technician Plus",
}

STATUS_NAMES = {
    "A": "Active",
    "C": "Canceled",
    "E": "Expired",
    "L": "Pending legal status",
    "P": "Parent station canceled",
    "T": "Terminated",
    "X": "Term pending",
}


@dataclass
class License:
    usi: str
    call: str = ""
    status: str = ""
    service: str = ""
    grant_date: str = ""
    expire_date: str = ""
    cancel_date: str = ""
    frn: str = ""
    first: str = ""
    middle: str = ""
    last: str = ""
    suffix: str = ""
    entity_name: str = ""
    op_class: str = ""
    previous_call: str = ""
    previous_class: str = ""

    @property
    def active(self):
        return self.status == "A"

    @property
    def personal(self):
        """A person's license (club stations have no operator class)."""
        return bool(self.op_class)

    @property
    def class_name(self):
        return CLASS_NAMES.get(self.op_class, self.op_class)

    @property
    def status_name(self):
        return STATUS_NAMES.get(self.status, self.status)

    def sort_key(self):
        # Active first, then the newest grant.
        return (self.active, iso_date(self.grant_date))


def iso_date(mmddyyyy):
    """ULS dates are MM/DD/YYYY; return YYYY-MM-DD (or "")."""
    parts = (mmddyyyy or "").split("/")
    if len(parts) != 3 or not all(p.isdigit() for p in parts):
        return ""
    m, d, y = parts
    return f"{y}-{int(m):02d}-{int(d):02d}"


def clean_call(call):
    return "".join((call or "").split()).upper()


def records(zf, name):
    """Yield the fields of each record in one .dat file of the zip."""
    kind = name[:2]
    need = MIN_PIPES[kind]
    try:
        raw = zf.open(name)
    except KeyError:
        return
    with raw, io.TextIOWrapper(raw, encoding="latin-1", newline="") as text:
        pending = ""
        for line in text:
            line = line.rstrip("\r\n")
            pending = f"{pending} {line}" if pending else line
            if pending.count("|") < need:
                continue
            yield pending.split("|")
            pending = ""
        if pending:
            yield pending.split("|")


def _get(fields, i):
    return fields[i].strip() if i < len(fields) else ""


@dataclass
class UlsIndex:
    """The licenses that matter to the roster, looked up a few ways."""

    licenses: dict = field(default_factory=dict)  # usi -> License

    def by_call(self, call):
        call = clean_call(call)
        return [l for l in self.licenses.values() if l.call == call]

    def by_frn(self, frn):
        return [l for l in self.licenses.values() if frn and l.frn == frn]

    def by_previous_call(self, call):
        call = clean_call(call)
        return [l for l in self.licenses.values() if l.previous_call == call]


def load(zip_path, calls, frns=()):
    """Read the licenses tied to these call signs or FRNs.

    Also keeps any license whose "previous call sign" is one of the calls,
    and every license held by an FRN found along the way, so a member who
    changed call signs is still found.
    """
    calls = {clean_call(c) for c in calls if c}
    frns = {f for f in frns if f}
    with zipfile.ZipFile(zip_path) as zf:
        # 1. Licenses whose previous call sign is a roster call.
        prev_usis = set()
        for f in records(zf, "AM.dat"):
            if clean_call(_get(f, AM_PREV_CALL)) in calls:
                prev_usis.add(_get(f, AM_USI))

        # 2. FRNs of the roster calls (old or new).
        for f in records(zf, "EN.dat"):
            if _get(f, EN_TYPE) not in ("L", ""):
                continue
            if clean_call(_get(f, EN_CALL)) in calls or _get(f, EN_USI) in prev_usis:
                frn = _get(f, EN_FRN)
                if frn:
                    frns.add(frn)

        # 3. Every license held by those FRNs, or under a roster call.
        index = UlsIndex()
        for f in records(zf, "EN.dat"):
            if _get(f, EN_TYPE) not in ("L", ""):
                continue
            usi = _get(f, EN_USI)
            call = clean_call(_get(f, EN_CALL))
            frn = _get(f, EN_FRN)
            if frn in frns or call in calls or usi in prev_usis:
                index.licenses[usi] = License(
                    usi=usi,
                    call=call,
                    frn=frn,
                    entity_name=_get(f, EN_NAME),
                    first=_get(f, EN_FIRST),
                    middle=_get(f, EN_MI),
                    last=_get(f, EN_LAST),
                    suffix=_get(f, EN_SUFFIX),
                )

        # 4. Header and amateur details for the kept licenses.
        for f in records(zf, "HD.dat"):
            lic = index.licenses.get(_get(f, HD_USI))
            if lic:
                lic.call = clean_call(_get(f, HD_CALL)) or lic.call
                lic.status = _get(f, HD_STATUS)
                lic.service = _get(f, HD_SERVICE)
                lic.grant_date = _get(f, HD_GRANT)
                lic.expire_date = _get(f, HD_EXPIRE)
                lic.cancel_date = _get(f, HD_CANCEL)
        for f in records(zf, "AM.dat"):
            lic = index.licenses.get(_get(f, AM_USI))
            if lic:
                lic.op_class = _get(f, AM_CLASS)
                lic.previous_call = clean_call(_get(f, AM_PREV_CALL))
                lic.previous_class = _get(f, AM_PREV_CLASS)
    return index
