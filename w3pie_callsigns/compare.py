"""Match roster members to FCC licenses and list what changed."""

import datetime as dt
import difflib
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
NAME_SPELLING = "name_spelling"
EXPIRING = "expiring"
SHARED_CALL = "shared_call"
NO_CALL = "no_call"
SILENT_KEY = "silent_key"
SPELLING = "spelling"
GMRS_CHANGED = "gmrs_changed"
GMRS_MISSING = "gmrs_missing"
GMRS_NOT_ACTIVE = "gmrs_not_active"
GMRS_NOT_FOUND = "gmrs_not_found"
GMRS_NAME_DIFFERS = "gmrs_name_differs"
GMRS_EXPIRING = "gmrs_expiring"

UPDATES = (CALL_CHANGED, CLASS_CHANGED, CLASS_MISSING, GMRS_CHANGED, GMRS_MISSING)
CHECKS = (NOT_ACTIVE, NOT_FOUND, NAME_DIFFERS, EXPIRING, SHARED_CALL,
          GMRS_NOT_ACTIVE, GMRS_NOT_FOUND, GMRS_NAME_DIFFERS, GMRS_EXPIRING)
TIDY = (SPELLING,)
NAMES = (NAME_SPELLING,)


def is_silent_key(text):
    """The roster's Category marks a member who has died ("Silent Key" or "SK")."""
    return norm(text) in ("silentkey", "sk")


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
    gmrs: str = ""  # GMRS call to show on the updated roster
    gmrs_license: object = None


SUFFIXES = {"jr", "sr", "ii", "iii", "iv", "v"}


def _last_name_parts(text):
    words = re.split(r"[\s\-]+", text or "")
    return {norm(w) for w in words if norm(w) and norm(w) not in SUFFIXES}


def _fcc_last(lic):
    return lic.last or lic.entity_name.split(",")[0]


def cased_like(roster, fcc):
    """The FCC's spelling of a name in the roster's style of capitals.

    The FCC often stores names in capitals ("MATTHEWS"). Letters the roster
    shares with it keep the roster's case, added letters are lower case, and
    a name the FCC writes in mixed case is kept as the FCC has it.
    """
    fcc = fcc.strip()
    if not fcc or fcc != fcc.upper() or not roster:
        return fcc
    out = []
    sm = difflib.SequenceMatcher(None, roster.lower(), fcc.lower())
    for op, a1, a2, b1, b2 in sm.get_opcodes():
        if op == "equal":
            out.append(roster[a1:a2])
        else:
            out.append(fcc[b1:b2].lower())
    text = "".join(out)
    return text[:1].upper() + text[1:]


def _name_matches(member, lic):
    """Same last name (ignores spaces, Jr./Sr., either half of a hyphenated name)."""
    mine = _last_name_parts(member.last)
    if not mine:
        return False
    if norm(member.last) == norm(_fcc_last(lic)):
        return True
    fcc = _last_name_parts(lic.last) | _last_name_parts(lic.entity_name.split(",")[0])
    return bool(mine & fcc)


def _name_close(member, lic):
    """Last names one or two letters apart ("Mathews" / "Matthews")."""
    a, b = norm(member.last), norm(_fcc_last(lic))
    return bool(a and b) and difflib.SequenceMatcher(None, a, b).ratio() >= 0.8


def _first_matches(member, lic):
    a, b = norm(member.first), norm(lic.first)
    if not a or not b:
        return True
    return a.startswith(b) or b.startswith(a) or difflib.SequenceMatcher(None, a, b).ratio() >= 0.8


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
        score = (_name_matches(member, lic) or _name_close(member, lic), frn == state_frn, lic.active, iso_date(lic.grant_date))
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
        r = Result(member=m, call=m.call, category=m.category, gmrs=m.gmrs)
        results.append(r)
        if is_silent_key(m.category):
            # Remembered on the roster; their license isn't checked.
            r.findings.append(Finding(SILENT_KEY, m))
            continue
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
        fcc_name = (" ".join(p for p in (lic.first, lic.last) if p) or lic.entity_name).title()
        if not _name_matches(m, lic):
            if not _name_close(m, lic):
                # Most likely the call was reissued to someone else. Change nothing.
                r.findings.append(Finding(NAME_DIFFERS, m, old=m.name, new=fcc_name, license=lic))
                r.license = None
                continue
            r.findings.append(Finding(NAME_SPELLING, m, old=m.last, new=cased_like(m.last, _fcc_last(lic)), license=lic))
        if len(calls_seen.get(m.call, [])) > 1 and lic.call == m.call and not _first_matches(m, lic):
            # Two members listed under one call; this license is the other one's.
            r.license = None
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


def _expiring(lic, today, days):
    expires = iso_date(lic.expire_date)
    if not expires:
        return ""
    left = (dt.date.fromisoformat(expires) - today).days
    return expires if 0 <= left <= days else ""


def check_gmrs(results, index, today=None, expiring_days=90):
    """Check each member's GMRS call sign against the FCC GMRS licenses.

    A member is tied to a GMRS license by the FRN of their amateur license
    (the same person has one FRN for both) or by the GMRS call on the roster
    when the license is in a name that matches theirs. A GMRS license covers
    the holder's family, so two members may share one.
    """
    today = today or dt.date.today()
    for r in results:
        m = r.member
        if any(f.kind == SILENT_KEY for f in r.findings):
            continue
        frns = set()
        if r.license is not None and r.license.frn:
            frns.add(r.license.frn)
        on_roster = index.by_call(m.gmrs) if m.gmrs else []
        for lic in on_roster:
            if lic.frn and (_name_matches(m, lic) or _name_close(m, lic)):
                frns.add(lic.frn)
        held = [l for f in frns for l in index.by_frn(f)]
        if m.gmrs:
            # The roster's call itself, when it belongs to the same family.
            held += [l for l in on_roster if l.frn in frns]
        if not held:
            if m.gmrs and on_roster:
                lic = max(on_roster, key=lambda l: l.sort_key())
                name = (" ".join(p for p in (lic.first, lic.last) if p) or lic.entity_name).title()
                r.findings.append(Finding(GMRS_NAME_DIFFERS, m, old=m.gmrs, new=name, license=lic))
            elif m.gmrs:
                r.findings.append(Finding(GMRS_NOT_FOUND, m, old=m.gmrs))
            continue
        # Prefer the roster's own call while it is active, then the newest active one.
        lic = max(held, key=lambda l: (l.active, l.call == m.gmrs, iso_date(l.grant_date)))
        r.gmrs_license = lic
        if not lic.active:
            if m.gmrs:
                when = iso_date(lic.expire_date or lic.cancel_date)
                r.findings.append(Finding(GMRS_NOT_ACTIVE, m, old=lic.call, new=lic.status_name, note=when, license=lic))
            continue
        if not m.gmrs:
            r.findings.append(Finding(GMRS_MISSING, m, new=lic.call, license=lic))
            r.gmrs = lic.call
        elif lic.call != m.gmrs:
            r.findings.append(Finding(GMRS_CHANGED, m, old=m.gmrs, new=lic.call, license=lic))
            r.gmrs = lic.call
        expires = _expiring(lic, today, expiring_days)
        if expires and m.gmrs:
            r.findings.append(Finding(GMRS_EXPIRING, m, old=lic.call, note=expires, license=lic))
    return results


def new_state(results, today=None):
    """What to remember for next time: each member's FRN and current license."""
    today = (today or dt.date.today()).isoformat()
    out = {}
    for r in results:
        lic = r.license
        if lic is None or not lic.frn:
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
        if r.gmrs_license is not None and r.gmrs_license.active:
            out[r.member.key]["gmrs"] = r.gmrs_license.call
            out[r.member.key]["gmrs_expires"] = iso_date(r.gmrs_license.expire_date)
    return out
