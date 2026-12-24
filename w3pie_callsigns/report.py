"""Write the report and the updated roster."""

import csv
import datetime as dt
import html
import io
import json
import re

from . import compare as c

LABELS = {
    c.CALL_CHANGED: "Update the roster",
    c.CLASS_CHANGED: "Update the roster",
    c.CLASS_MISSING: "Update the roster",
    c.NOT_ACTIVE: "Please check",
    c.NOT_FOUND: "Please check",
    c.NAME_DIFFERS: "Please check",
    c.EXPIRING: "Please check",
    c.SHARED_CALL: "Please check",
    c.SPELLING: "Spelling fixed in the updated roster",
}


def _who(m):
    return m.name or f"Row {m.row}"


def _link(lic):
    return f" ([FCC]({c.ULS_LICENSE_URL.format(usi=lic.usi)}))" if lic is not None and lic.usi else ""


def line(f):
    m = f.member
    who = f"**{_who(m)}**"
    if f.kind == c.CALL_CHANGED:
        return f"- {who}: new call sign {f.old} → {f.new}{_link(f.license)}"
    if f.kind == c.CLASS_CHANGED:
        return f"- {who} ({m.call}): {f.old} → {f.new}{_link(f.license)}"
    if f.kind == c.CLASS_MISSING:
        return f"- {who} ({m.call}): roster has no class; FCC shows {f.new}{_link(f.license)}"
    if f.kind == c.NOT_ACTIVE:
        when = f" since {f.note}" if f.note else ""
        return f"- {who}: {f.old} is {f.new} at the FCC{when}{_link(f.license)}"
    if f.kind == c.NOT_FOUND:
        return f"- {who}: {f.old} isn't in the FCC amateur license data"
    if f.kind == c.NAME_DIFFERS:
        return f"- {who} ({m.call}): the FCC license is in the name {f.new}{_link(f.license)}"
    if f.kind == c.EXPIRING:
        return f"- {who}: {f.old} expires {f.note}{_link(f.license)}"
    if f.kind == c.SHARED_CALL:
        return f"- {who} shares {m.call} with {f.note} on the roster"
    if f.kind == c.GMRS_CHANGED:
        return f"- {who}: new GMRS call sign {f.old} → {f.new}{_link(f.license)}"
    if f.kind == c.GMRS_MISSING:
        return f"- {who} ({m.call}): roster has no GMRS call; FCC shows {f.new}{_link(f.license)}"
    if f.kind == c.GMRS_NOT_ACTIVE:
        when = f" since {f.note}" if f.note else ""
        return f"- {who}: GMRS {f.old} is {f.new} at the FCC{when}{_link(f.license)}"
    if f.kind == c.GMRS_NOT_FOUND:
        return f"- {who}: GMRS {f.old} isn't in the FCC GMRS license data"
    if f.kind == c.GMRS_NAME_DIFFERS:
        return f"- {who}: GMRS {f.old} is licensed to {f.new}{_link(f.license)}"
    if f.kind == c.GMRS_EXPIRING:
        return f"- {who}: GMRS {f.old} expires {f.note}{_link(f.license)}"
    if f.kind == c.NAME_SPELLING:
        return f"- {who} ({m.call}): the FCC spells the last name {f.new}{_link(f.license)}"
    if f.kind == c.SPELLING:
        return f"- Row {m.row}: \"{f.old}\" → {f.new}"
    return f"- {who}: {f.kind}"


def counts(results):
    updates = sum(1 for r in results for f in r.findings if f.kind in c.UPDATES)
    checks = sum(1 for r in results for f in r.findings if f.kind in c.CHECKS)
    return updates, checks


def markdown(results, data_date="", roster_source="", gmrs_note=""):
    updates, checks = counts(results)
    out = ["# W3PIE roster check", ""]
    facts = [f"{len(results)} roster rows"]
    if roster_source:
        facts.append(f"roster from {roster_source}")
    if data_date:
        facts.append(f"FCC data of {data_date}")
    out += [", ".join(facts) + ".", ""]
    if gmrs_note:
        out += [gmrs_note, ""]
    if not updates and not checks:
        out += ["Everyone on the roster matches the FCC data.", ""]
    sections = [
        ("Update the roster", c.UPDATES),
        ("Please check", c.CHECKS),
        ("Spelling fixed in the updated roster", c.TIDY),
        ("Name spelled differently at the FCC (roster not changed)", c.NAMES),
    ]
    for title, kinds in sections:
        lines = [line(f) for r in results for f in r.findings if f.kind in kinds]
        if lines:
            out += [f"## {title} ({len(lines)})", ""] + lines + [""]
    no_call = [_who(r.member) for r in results for f in r.findings if f.kind == c.NO_CALL]
    if no_call:
        out += [f"Not checked (no call sign on the roster): {', '.join(no_call)}.", ""]
    sk = [_who(r.member) for r in results for f in r.findings if f.kind == c.SILENT_KEY]
    if sk:
        out += [f"Silent keys (not checked): {', '.join(sk)}.", ""]
    out += [
        "The updated roster (data/roster.csv in the repository, and roster.html in",
        "the run's download) has the changes above applied. Nothing on w3pie.org is",
        "changed by this check.",
        "",
    ]
    return "\n".join(out)


def updated_rows(results, headings):
    rows = []
    for r in results:
        m = r.member
        cols = dict(m.columns)
        if m.call_col:
            cols[m.call_col] = r.call
        if m.class_col:
            cols[m.class_col] = r.category
        if m.gmrs_col:
            cols[m.gmrs_col] = r.gmrs
        rows.append([cols.get(h, "") for h in headings])
    return rows


def roster_csv(results, headings):
    buf = io.StringIO()
    w = csv.writer(buf, lineterminator="\n")
    w.writerow([h.strip() for h in headings])
    w.writerows(updated_rows(results, headings))
    return buf.getvalue()


def roster_html(results, headings):
    """A plain table to paste into the roster page (block editor: Custom HTML)."""
    out = ['<figure class="wp-block-table"><table>', "<thead><tr>"]
    out += [f"<th>{html.escape(h.strip())}</th>" for h in headings]
    out += ["</tr></thead>", "<tbody>"]
    for row in updated_rows(results, headings):
        out.append("<tr>" + "".join(f"<td>{html.escape(v)}</td>" for v in row) + "</tr>")
    out += ["</tbody>", "</table></figure>", ""]
    return "\n".join(out)


SECTIONS = (
    ("update", c.UPDATES),
    ("check", c.CHECKS),
    ("tidy", c.TIDY),
    ("names", c.NAMES),
)

_LINK = re.compile(r" \(\[FCC\]\((https://[^)\s]+)\)\)$")


def item(f):
    """One finding as plain text plus its FCC link, for the WordPress plugin."""
    text = line(f)[2:].replace("**", "")
    url = ""
    m = _LINK.search(text)
    if m:
        url, text = m.group(1), text[: m.start()]
    return text, url


def edits(results, headings):
    """Cell changes for the roster page: group (call, class, spelling, gmrs or
    name), row, member name, column, from, to.

    Name corrections are offered here but left out of roster.csv, because the
    FCC's spelling isn't always the right one: the webmaster decides."""
    out = []
    for r, row in zip(results, updated_rows(results, headings)):
        m = r.member
        for f in r.findings:
            if f.kind != c.NAME_SPELLING or not f.new or f.new == m.last:
                continue
            if m.last_col:
                column, old, new = m.last_col, m.columns.get(m.last_col, ""), f.new
            elif m.name_col:
                column, old = m.name_col, m.columns.get(m.name_col, "")
                new = " ".join(p for p in (m.first, f.new) if p)
            else:
                continue
            out.append({
                "group": "name",
                "row": m.row,
                "last": m.last,
                "first": m.first,
                "column": column.strip(),
                "from": old,
                "to": new,
            })
        for heading, new in zip(headings, row):
            if heading not in (m.call_col, m.class_col, m.gmrs_col) or not heading:
                continue
            old = m.columns.get(heading, "")
            if new != old:
                if heading == m.call_col:
                    group = "call"
                elif heading == m.gmrs_col:
                    group = "gmrs"
                elif any(f.kind in (c.CLASS_CHANGED, c.CLASS_MISSING) for f in r.findings):
                    group = "class"
                else:
                    group = "spelling"
                out.append({
                    "group": group,
                    "row": m.row,
                    "last": m.last,
                    "first": m.first,
                    "column": heading.strip(),
                    "from": old,
                    "to": new,
                })
    return out


def findings_json(results, headings, data_date="", gmrs_date="", roster_source="", generated=None):
    """Everything the W3PIE Roster Check plugin needs, as one JSON document."""
    updates, checks = counts(results)
    items = []
    for section, kinds in SECTIONS:
        for r in results:
            for f in r.findings:
                if f.kind in kinds:
                    text, url = item(f)
                    items.append({
                        "section": section,
                        "kind": f.kind,
                        "row": f.member.row,
                        "name": _who(f.member),
                        "text": text,
                        "fcc_url": url,
                    })
    no_call = [_who(r.member) for r in results for f in r.findings if f.kind == c.NO_CALL]
    doc = {
        "version": 1,
        "generated": generated or dt.datetime.now(dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "fcc_data_date": data_date,
        "gmrs_data_date": gmrs_date,
        "roster_source": roster_source,
        "counts": {"members": len(results), "updates": updates, "checks": checks},
        "items": items,
        "not_checked": no_call,
        "silent_keys": [_who(r.member) for r in results for f in r.findings if f.kind == c.SILENT_KEY],
        "edits": edits(results, headings),
    }
    return json.dumps(doc, indent=2, ensure_ascii=False) + "\n"
