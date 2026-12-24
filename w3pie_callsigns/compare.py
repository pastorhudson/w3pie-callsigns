"""Match roster members to FCC licenses and list what changed."""

import datetime as dt
import re
from dataclasses import dataclass, field

from .roster import norm
from .uls import iso_date

ULS_LICENSE_URL = "https://wireless2.fcc.gov/UlsApp/UlsSearch/license.jsp?licKey={usi}"

# Findings, in the order the report lists them.
CALL_CHANGED = "call_changed"
CLASS_CHANGED = "class_changed"
CLASS_MISSING = "class_missing"
NOT_ACTIVE = "not_active"
NOT_FOUND = "not_found"
NAME_DIFFERS = "name_differs"
EXPIRING = "expiring"
SHARED_CALL = "shared_call"
NO_CALL = "no_call"
SPELLING = "spelling"

UPDATES = (CALL_CHANGED, CLASS_CHANGED, CLASS_MISSING)
CHECKS = (NOT_ACTIVE, NOT_FOUND, NAME_DIFFERS, EXPIRING, SHARED_CALL)
TIDY = (SPELLING,)


def roster_class(text):
    """Map the roster's Category text to an FCC class name, or None.

    Accepts the usual spellings and small typos ("Technitian", "Genera;").
    Returns None for text that isn't a license class ("Family member").
    """
    t = norm(text)
    if not t:
        return None
    if t.startswith("techplus") or t.startswith("technicianplus") or t == "tp":
        return "Technician Plus"
    if t.startswith("tech"):
        return "Technician"
    if t.startswith("gen"):
        return "General"
    if "extra" in t:
        return "Extra"
    if t.startswith("adv"):
        return "Advanced"
    if t.startswith("nov"):
        return "Novice"
    return None


@dataclass
class Finding:
    kind: str
    member: object
    old: str = ""
    new: str = ""
    note: str = ""
    license: object = None


@dataclass
class Result:
    member: object
    license: object = None  # best FCC license found, or None
    findings: list = field(default_factory=list)
    call: str = ""  # call to show on the updated roster
    category: str = ""  # category to show on the updated roster


SUFFIXES = {"jr", "sr", "ii", "iii", "iv", "v"}


def _last_name_parts(text):
    words = re.split(r"[\s\-]+", text or "")
    return {norm(w) for w in words if norm(w) and norm(w) not in SUFFIXES}


def _name_matches(member, lic):
    """Same last name (ignores Jr./Sr., and either half of a hyphenated name)."""
    mine = _last_name_parts(member.last)
    if not mine:
        return False
    fcc = _last_name_parts(lic.last) | _last_name_parts(lic.entity_name.split(",")[0])
    return bool(mine & fcc)


def pick_license(member, index, state_frn=""):
    """The FCC license that belongs to this member now, or None."""
    call = member.call
    found = list(index.by_call(call)) + list(index.by_previous_call(call))
    frns = {l.frn for l in found if l.frn}
    if state_frn:
        frns.add(state_frn)
    best, best_score = None, None
    for frn in frns:
        held = [l for l in index.by_frn(frn) if l.personal] or index.by_frn(frn)
        if not held:
            continue
        lic = max(held, key=lambda l: l.sort_key())
        score = (_name_matches(member, lic), frn == state_frn, lic.active, iso_date(lic.grant_date))
        if best_score is None or score > best_score:
            best, best_score = lic, score
    if best is None:
        # Nothing tied to an FRN; fall back to the call itself.
        held = [l for l in found if l.call == call]
        if held:
            best = max(held, key=lambda l: l.sort_key())
    return best


def check(members, index, state=None, today=None, expiring_days=90):
    state = state or {}
    today = today or dt.date.today()
    calls_seen = {}
    for m in members:
        if m.call:
            calls_seen.setdefault(m.call, []).append(m)

    results = []
    for m in members:
        r = Result(member=m, call=m.call, category=m.category)
        results.append(r)
        wanted_class = roster_class(m.category)
        if wanted_class and m.category != wanted_class:
            r.findings.append(Finding(SPELLING, m, old=m.category, new=wanted_class))
            r.category = wanted_class
        if not m.call:
            r.findings.append(Finding(NO_CALL, m))
            continue
        if len(calls_seen.get(m.call, [])) > 1:
            others = [o.name for o in calls_seen[m.call] if o is not m]
            r.findings.append(Finding(SHARED_CALL, m, note=", ".join(others)))

        saved = state.get(m.key) or {}
        lic = pick_license(m, index, saved.get("frn", ""))
        r.license = lic
        if lic is None:
            r.findings.append(Finding(NOT_FOUND, m, old=m.call))
            continue
        if not _name_matches(m, lic):
            # Most likely the call was reissued to someone else, or the roster
            # spells the name differently. Either way, change nothing.
            fcc_name = " ".join(p for p in (lic.first, lic.last) if p) or lic.entity_name
            r.findings.append(Finding(NAME_DIFFERS, m, old=m.name, new=fcc_name.title(), license=lic))
            continue
        if not lic.active:
            r.findings.append(
                Finding(NOT_ACTIVE, m, old=lic.call, new=lic.status_name, note=iso_date(lic.expire_date or lic.cancel_date), license=lic)
            )
            continue
        if lic.call != m.call:
            r.findings.append(Finding(CALL_CHANGED, m, old=m.call, new=lic.call, license=lic))
            r.call = lic.call
        if lic.class_name:
            if wanted_class and wanted_class != lic.class_name:
                r.findings.append(Finding(CLASS_CHANGED, m, old=wanted_class, new=lic.class_name, license=lic))
                r.category = lic.class_name
            elif not m.category:
                r.findings.append(Finding(CLASS_MISSING, m, new=lic.class_name, license=lic))
                r.category = lic.class_name
        expires = iso_date(lic.expire_date)
        if expires:
            days = (dt.date.fromisoformat(expires) - today).days
            if 0 <= days <= expiring_days:
                r.findings.append(Finding(EXPIRING, m, old=lic.call, note=expires, license=lic))
    return results


def new_state(results, today=None):
    """What to remember for next time: each member's FRN and current license."""
    today = (today or dt.date.today()).isoformat()
    out = {}
    for r in results:
        lic = r.license
        if lic is None or not lic.frn or any(f.kind == NAME_DIFFERS for f in r.findings):
            continue
        out[r.member.key] = {
            "name": r.member.name,
            "frn": lic.frn,
            "call": lic.call,
            "class": lic.class_name,
            "status": lic.status_name,
            "expires": iso_date(lic.expire_date),
            "checked": today,
        }
    return out
