"""Check the W3PIE roster against the FCC amateur license data.

    python -m w3pie_callsigns --uls l_amat.zip --roster-url URL --out out
    python -m w3pie_callsigns --uls l_amat.zip --roster-file roster.csv --out out

With --gmrs (l_gmrs.zip), the roster's GMRS column is checked too.

Writes out/report.md, out/roster.csv, out/roster.html, out/findings.json
(read by the W3PIE Roster Check WordPress plugin) and out/summary.json.
With --state, members' FRNs are read from and saved to that JSON file, so a
member can still be followed after their old call sign leaves the FCC data.
"""

import argparse
import datetime as dt
import json
import os
import sys
import urllib.request
import zipfile

from . import compare, report, roster, uls

USER_AGENT = "w3pie-callsigns roster check (+https://github.com/pastorhudson/w3pie-callsigns)"


def fetch(url):
    req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
    with urllib.request.urlopen(req, timeout=60) as resp:
        return resp.read().decode(resp.headers.get_content_charset() or "utf-8", "replace")


def data_date(zip_path):
    """Date of the FCC file, from the newest entry in the zip."""
    with zipfile.ZipFile(zip_path) as zf:
        stamps = [i.date_time for i in zf.infolist()]
    if not stamps:
        return ""
    y, m, d = max(stamps)[:3]
    return f"{y}-{m:02d}-{d:02d}"


def load_state(path):
    if not path or not os.path.exists(path):
        return {}
    with open(path, encoding="utf-8") as f:
        return json.load(f).get("members", {})


def main(argv=None):
    p = argparse.ArgumentParser(prog="w3pie_callsigns", description=__doc__.splitlines()[0])
    p.add_argument("--uls", required=True, help="FCC l_amat.zip")
    p.add_argument("--gmrs", help="FCC l_gmrs.zip, to check the roster's GMRS column")
    src = p.add_mutually_exclusive_group(required=True)
    src.add_argument("--roster-url", help="roster page with a table that has a Call column")
    src.add_argument("--roster-file", help="roster as .csv or saved .html")
    p.add_argument("--state", help="JSON file of members' FRNs (read, and written with --write-state)")
    p.add_argument("--write-state", action="store_true")
    p.add_argument("--out", default="out")
    p.add_argument("--expiring-days", type=int, default=90)
    args = p.parse_args(argv)

    if args.roster_url:
        members, headings = roster.from_html(fetch(args.roster_url))
        source = args.roster_url
    else:
        with open(args.roster_file, encoding="utf-8-sig") as f:
            text = f.read()
        if args.roster_file.lower().endswith((".html", ".htm")):
            members, headings = roster.from_html(text)
        else:
            members, headings = roster.from_csv(text)
        source = os.path.basename(args.roster_file)
    if not members:
        print("No roster table with a Call column was found.", file=sys.stderr)
        return 2

    state = load_state(args.state)
    index = uls.load(
        args.uls,
        calls=[m.call for m in members] + [s.get("call", "") for s in state.values()],
        frns=[s.get("frn", "") for s in state.values()],
    )
    results = compare.check(members, index, state, expiring_days=args.expiring_days)
    gmrs_note = ""
    gmrs_date = ""
    if args.gmrs and any(m.gmrs_col for m in members[:1]):
        gindex = uls.load(
            args.gmrs,
            calls=[m.gmrs for m in members if m.gmrs],
            frns=[r.license.frn for r in results if r.license is not None and r.license.frn],
        )
        compare.check_gmrs(results, gindex, expiring_days=args.expiring_days)
        gmrs_date = data_date(args.gmrs)
        gmrs_note = f"GMRS calls checked against FCC GMRS data of {gmrs_date}."
    elif any(m.gmrs_col for m in members[:1]):
        gmrs_note = "GMRS calls were not checked this time (no FCC GMRS file)."
    updates, checks = report.counts(results)

    os.makedirs(args.out, exist_ok=True)
    md = report.markdown(results, data_date=data_date(args.uls), roster_source=source, gmrs_note=gmrs_note)
    files = {
        "report.md": md,
        "roster.csv": report.roster_csv(results, headings),
        "roster.html": report.roster_html(results, headings),
        "findings.json": report.findings_json(
            results, headings, data_date=data_date(args.uls), gmrs_date=gmrs_date, roster_source=source
        ),
        "summary.json": json.dumps({"members": len(results), "updates": updates, "checks": checks}) + "\n",
    }
    for name, text in files.items():
        with open(os.path.join(args.out, name), "w", encoding="utf-8") as f:
            f.write(text)

    if args.state and args.write_state:
        saved = load_state(args.state)
        saved.update(compare.new_state(results))
        # Forget members who are on the roster but matched no license this
        # time (not found, call now someone else's, or another member's call),
        # so a wrong FRN is never carried forward.
        keys = {r.member.key for r in results if r.license is not None}
        saved = {k: v for k, v in sorted(saved.items()) if k in keys}
        os.makedirs(os.path.dirname(args.state) or ".", exist_ok=True)
        with open(args.state, "w", encoding="utf-8") as f:
            json.dump({"updated": dt.date.today().isoformat(), "members": saved}, f, indent=2)
            f.write("\n")

    print(f"{len(results)} roster rows, {len(index.licenses)} FCC licenses matched.")
    print(f"{updates} roster updates, {checks} to check.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
