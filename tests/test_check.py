import datetime as dt
import json
import os
import tempfile
import unittest

from w3pie_callsigns import __main__ as cli
from w3pie_callsigns import compare, report, roster, uls

from .fixtures import en, make_zip

TODAY = dt.date(2026, 12, 24)

ROSTER_HTML = """
<h2>Members of UARC – W3PIE</h2>
<figure class="wp-block-table"><table><thead>
<tr><th>#</th><th>Last</th><th>First</th><th>Call</th><th>GMRS</th><th>Category</th><th>Anniversary</th></tr>
</thead><tbody>
<tr><td>1</td><td>Aesoph</td><td>Michael</td><td>KC3GMG</td><td>WRAA111</td><td>General</td><td></td></tr>
<tr><td>2</td><td>Bachinski</td><td>Eric</td><td>KC3QBT</td><td></td><td>Technician</td><td></td></tr>
<tr><td>3</td><td>Barchiesi</td><td>Stephen</td><td>KB3IVK</td><td>WRCC333</td><td>General</td><td>2/4/2026</td></tr>
<tr><td>4</td><td>Dorsey</td><td>Ann</td><td>KC3OLD</td><td>WRDD444</td><td>Extra</td><td></td></tr>
<tr><td>5</td><td>Evans</td><td>Bob</td><td>N3EXP</td><td>WREE555</td><td>General</td><td></td></tr>
<tr><td>6</td><td>Fry</td><td>Carl</td><td>KC3NONE</td><td></td><td>General</td><td></td></tr>
<tr><td>7</td><td>Gage</td><td>Dina</td><td>KC3RE</td><td></td><td>General</td><td></td></tr>
<tr><td>8</td><td>Hart</td><td>Cathy</td><td></td><td></td><td>Family member</td><td></td></tr>
<tr><td>9</td><td>Ives</td><td>Joe</td><td>kc3typ</td><td></td><td>Technitian</td><td></td></tr>
<tr><td>10</td><td>Poland</td><td>Harold</td><td>KB3OQH</td><td>WRPP666</td><td>Advanced</td><td></td></tr>
<tr><td>11</td><td>Poland</td><td>Ginger</td><td>KB3OQH</td><td>WRPP666</td><td>Advanced</td><td></td></tr>
<tr><td>12</td><td>Quinn</td><td>Pat</td><td>W3SOON</td><td>WRQQ777</td><td>Extra</td><td></td></tr>
<tr><td>13</td><td>Ross</td><td>Lee</td><td>KC3NEW</td><td>WROLD88</td><td></td><td></td></tr>
<tr><td>14</td><td>Mathews</td><td>Bill</td><td>KD3DBL</td><td></td><td>Technician</td><td></td></tr>
</tbody></table></figure>
<p>Not all members are pictured.</p>
"""

LICENSES = [
    dict(usi="1", call="KC3GMG", first="Michael", last="Aesoph", frn="0000000001", cls="G"),
    # Upgraded Technician -> General, same call.
    dict(usi="2", call="KC3QBT", first="Eric", last="Bachinski", frn="0000000002", cls="G", prev_cls="T"),
    # New vanity call: old license canceled, new one points back to it.
    dict(usi="3", call="KB3IVK", first="Stephen", last="Barchiesi", frn="0000000003", cls="G", status="C",
         grant="02/01/2015", cancel="06/01/2026"),
    dict(usi="4", call="W3SB", first="Stephen", last="Barchiesi", frn="0000000003", cls="E", prev="KB3IVK",
         prev_cls="G", grant="06/01/2026"),
    # Ann changed calls long ago; old call no longer in the data (found by saved FRN).
    dict(usi="5", call="AD3NEW", first="Ann", last="Dorsey", frn="0000000005", cls="E", grant="03/01/2024"),
    # Expired.
    dict(usi="6", call="N3EXP", first="Bob", last="Evans", frn="0000000006", cls="G", status="E",
         expire="03/01/2025"),
    # Dina's old call was reissued to a stranger after hers lapsed.
    dict(usi="7", call="KC3RE", first="Zed", last="Stranger", frn="0000000099", cls="T", grant="09/01/2026"),
    dict(usi="8", call="KC3TYP", first="Joe", last="Ives", frn="0000000008", cls="T"),
    dict(usi="9", call="KB3OQH", first="Harold", last="Poland", frn="0000000009", cls="A", expire="01/31/2027"),
    # Roster spells the name a little differently; still the same person.
    dict(usi="13", call="KD3DBL", first="William", last="Matthews", frn="0000000013", cls="G"),
    dict(usi="10", call="W3SOON", first="Pat", last="Quinn", frn="0000000010", cls="E", expire="02/01/2027"),
    dict(usi="11", call="KC3NEW", first="Lee", last="Ross", frn="0000000011", cls="T"),
    # Someone unrelated, never matched.
    dict(usi="12", call="K3XYZ", first="No", last="Body", frn="0000000012", cls="T"),
]

GMRS = [
    dict(usi="101", call="WRAA111", first="Michael", last="Aesoph", frn="0000000001"),
    # Bachinski has a GMRS license the roster doesn't list.
    dict(usi="102", call="WRBB222", first="Eric", last="Bachinski", frn="0000000002"),
    dict(usi="103", call="WRCC333", first="Stephen", last="Barchiesi", frn="0000000003", status="E",
         expire="05/01/2026"),
    dict(usi="105", call="WREE555", first="Zed", last="Stranger", frn="0000000099"),
    # Harold's license; Ginger, his family, is listed under it too.
    dict(usi="109", call="WRPP666", first="Harold", last="Poland", frn="0000000009"),
    dict(usi="110", call="WRQQ777", first="Pat", last="Quinn", frn="0000000010", expire="01/15/2027"),
    # Ross let WROLD88 expire and later got WRNEW99.
    dict(usi="111", call="WROLD88", first="Lee", last="Ross", frn="0000000011", status="E",
         grant="01/01/2014", expire="01/01/2024"),
    dict(usi="112", call="WRNEW99", first="Lee", last="Ross", frn="0000000011", grant="06/01/2025",
         expire="06/01/2035"),
]

STATE = {
    "dorsey|ann": {"frn": "0000000005", "call": "KC3OLD"},
    # Saved by an earlier version that read Harold's license as Ginger's.
    "poland|ginger": {"frn": "0000000009", "call": "KB3OQH"},
}


def run():
    members, headings = roster.from_html(ROSTER_HTML)
    calls = [m.call for m in members] + [s["call"] for s in STATE.values()]
    index = uls.load(make_zip(LICENSES), calls, [s["frn"] for s in STATE.values()])
    results = compare.check(members, index, STATE, today=TODAY)
    gindex = uls.load(make_zip(GMRS, gmrs=True), [m.gmrs for m in members if m.gmrs],
                      [r.license.frn for r in results if r.license is not None])
    compare.check_gmrs(results, gindex, today=TODAY)
    return members, headings, results


def kinds(results, last, first=None):
    for r in results:
        if r.member.last == last and (first is None or r.member.first == first):
            return {f.kind: f for f in r.findings}, r
    raise AssertionError(last)


class RosterTest(unittest.TestCase):
    def test_reads_table(self):
        members, headings = roster.from_html(ROSTER_HTML)
        self.assertEqual(len(members), 14)
        self.assertEqual(headings[3], "Call")
        self.assertEqual(members[0].name, "Michael Aesoph")
        self.assertEqual(members[8].call, "KC3TYP")
        self.assertEqual(members[0].key, "aesoph|michael")

    def test_csv_with_name_column(self):
        members, _ = roster.from_csv("Name,Call Sign\nRon Hudson,N3RON\n")
        self.assertEqual((members[0].first, members[0].last, members[0].call), ("Ron", "Hudson", "N3RON"))

    def test_no_call_column(self):
        self.assertEqual(roster.from_html("<table><tr><th>A</th></tr><tr><td>1</td></tr></table>"), ([], []))


class ClassNameTest(unittest.TestCase):
    def test_spellings(self):
        cases = {"Technitian": "Technician", "Genera;": "General", "Amateur Extra": "Extra",
                 "Tech Plus": "Technician Plus", "Advanced": "Advanced", "Family member": None, "": None}
        for text, want in cases.items():
            self.assertEqual(compare.roster_class(text), want, text)


class SilentKeyTest(unittest.TestCase):
    def test_not_checked(self):
        html = ROSTER_HTML.replace("<td>N3EXP</td><td>WREE555</td><td>General</td>", "<td>N3EXP</td><td>WREE555</td><td>Silent Key</td>")
        members, headings = roster.from_html(html)
        index = uls.load(make_zip(LICENSES), [m.call for m in members])
        results = compare.check(members, index, {}, today=TODAY)
        gindex = uls.load(make_zip(GMRS, gmrs=True), [m.gmrs for m in members if m.gmrs])
        compare.check_gmrs(results, gindex, today=TODAY)
        found, r = kinds(results, "Evans")
        self.assertEqual(set(found), {"silent_key"})
        self.assertEqual((r.call, r.category, r.gmrs), ("N3EXP", "Silent Key", "WREE555"))
        md = report.markdown(results)
        self.assertIn("Silent keys (not checked): Bob Evans.", md)
        self.assertNotIn("Bob Evans**: N3EXP is Expired", md)
        doc = json.loads(report.findings_json(results, headings))
        self.assertEqual(doc["silent_keys"], ["Bob Evans"])
        self.assertNotIn("Evans", [e["last"] for e in doc["edits"]])
        self.assertNotIn("evans|bob", compare.new_state(results, today=TODAY))

    def test_spellings(self):
        for text in ("Silent Key", "silent key", "SK", "S.K."):
            self.assertTrue(compare.is_silent_key(text), text)
        self.assertFalse(compare.is_silent_key("Extra"))


class NameTest(unittest.TestCase):
    def test_last_names(self):
        def m(last):
            return roster.Member(row=1, columns={"Last": last}, last_col="Last")
        lic = uls.License(usi="1", last="SMITH-JONES", entity_name="SMITH-JONES, ANN")
        self.assertTrue(compare._name_matches(m("Jones"), lic))
        self.assertTrue(compare._name_matches(m("Smith-Jones"), lic))
        self.assertFalse(compare._name_matches(m("Smithson"), lic))
        self.assertTrue(compare._name_matches(m("DeGusipe"), uls.License(usi="3", last="DE GUSIPE")))
        self.assertTrue(compare._name_close(m("Pavelchik"), uls.License(usi="4", last="PAVELCIK")))
        self.assertFalse(compare._name_close(m("Gage"), uls.License(usi="5", last="STRANGER")))
        lic = uls.License(usi="2", last="WALKER", suffix="JR")
        self.assertTrue(compare._name_matches(m("Walker Jr."), lic))


class UlsTest(unittest.TestCase):
    def test_joins_broken_record(self):
        broken = en("50", "W3BRK", "Al", "Broken", "0000000050").split("|")
        broken[7] = "BROKEN,\r\nAL"
        index = uls.load(make_zip([], raw_en="|".join(broken) + "\r\n"), ["W3BRK"])
        self.assertEqual(index.licenses["50"].frn, "0000000050")

    def test_only_keeps_what_matters(self):
        index = uls.load(make_zip(LICENSES), ["KC3GMG"])
        self.assertEqual(set(index.licenses), {"1"})
        self.assertEqual(index.licenses["1"].class_name, "General")


class CheckTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.members, cls.headings, cls.results = run()

    def test_unchanged(self):
        found, r = kinds(self.results, "Aesoph")
        self.assertEqual(found, {})
        self.assertEqual(r.call, "KC3GMG")

    def test_upgrade(self):
        found, r = kinds(self.results, "Bachinski")
        self.assertEqual((found["class_changed"].old, found["class_changed"].new), ("Technician", "General"))
        self.assertEqual(r.category, "General")

    def test_new_call_and_upgrade(self):
        found, r = kinds(self.results, "Barchiesi")
        self.assertEqual(found["call_changed"].new, "W3SB")
        self.assertEqual(found["class_changed"].new, "Extra")
        self.assertEqual((r.call, r.category), ("W3SB", "Extra"))

    def test_followed_by_saved_frn(self):
        found, r = kinds(self.results, "Dorsey")
        self.assertEqual(found["call_changed"].new, "AD3NEW")

    def test_expired(self):
        found, r = kinds(self.results, "Evans")
        self.assertEqual(found["not_active"].new, "Expired")
        self.assertEqual(r.call, "N3EXP")

    def test_not_found(self):
        found, _ = kinds(self.results, "Fry")
        self.assertIn("not_found", found)

    def test_reissued_call_is_not_applied(self):
        found, r = kinds(self.results, "Gage")
        self.assertEqual(found["name_differs"].new, "Zed Stranger")
        self.assertEqual(r.call, "KC3RE")
        self.assertNotIn("class_changed", found)

    def test_no_call(self):
        found, r = kinds(self.results, "Hart")
        self.assertIn("no_call", found)
        self.assertEqual(r.category, "Family member")

    def test_spelling(self):
        found, r = kinds(self.results, "Ives")
        self.assertEqual(found["spelling"].new, "Technician")
        self.assertNotIn("class_changed", found)

    def test_shared_call(self):
        found, r = kinds(self.results, "Poland", "Ginger")
        # The license is Harold's: Ginger gets only the shared-call note.
        self.assertEqual(set(found), {"shared_call"})
        self.assertEqual(found["shared_call"].note, "Harold Poland")
        self.assertIsNone(r.license)
        found, r = kinds(self.results, "Poland", "Harold")
        self.assertEqual(set(found), {"shared_call", "expiring"})

    def test_name_spelled_differently(self):
        found, r = kinds(self.results, "Mathews")
        self.assertEqual(found["name_spelling"].new, "Matthews")
        self.assertEqual(found["class_changed"].new, "General")
        self.assertEqual(r.category, "General")

    def test_expiring(self):
        found, _ = kinds(self.results, "Quinn")
        self.assertEqual(found["expiring"].note, "2027-02-01")

    def test_class_missing(self):
        found, r = kinds(self.results, "Ross")
        self.assertEqual(found["class_missing"].new, "Technician")
        self.assertEqual(r.category, "Technician")

    def test_state_skips_doubtful(self):
        state = compare.new_state(self.results, today=TODAY)
        self.assertEqual(state["barchiesi|stephen"]["call"], "W3SB")
        self.assertEqual(state["barchiesi|stephen"]["frn"], "0000000003")
        self.assertNotIn("gage|dina", state)
        self.assertNotIn("fry|carl", state)

    def test_report(self):
        md = report.markdown(self.results, data_date="2026-12-20")
        self.assertIn("**Stephen Barchiesi**: new call sign KB3IVK → W3SB", md)
        self.assertIn("**Eric Bachinski** (KC3QBT): Technician → General", md)
        self.assertIn("licKey=4", md)
        self.assertIn("## Update the roster (8)", md)
        self.assertIn("**Bill Mathews** (KD3DBL): the FCC spells the last name Matthews", md)
        self.assertIn("Not checked (no call sign on the roster): Cathy Hart.", md)

    def test_updated_roster(self):
        text = report.roster_csv(self.results, self.headings)
        lines = text.splitlines()
        self.assertEqual(lines[0], "#,Last,First,Call,GMRS,Category,Anniversary")
        self.assertEqual(lines[3], "3,Barchiesi,Stephen,W3SB,WRCC333,Extra,2/4/2026")
        self.assertEqual(lines[9], "9,Ives,Joe,KC3TYP,,Technician,")
        html = report.roster_html(self.results, self.headings)
        self.assertIn("<td>W3SB</td>", html)


class GmrsTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.members, cls.headings, cls.results = run()

    def gmrs(self, last, first=None):
        found, r = kinds(self.results, last, first)
        return {k: v for k, v in found.items() if k.startswith("gmrs")}, r

    def test_reads_column(self):
        self.assertEqual(self.members[0].gmrs, "WRAA111")

    def test_unchanged(self):
        self.assertEqual(self.gmrs("Aesoph")[0], {})

    def test_missing_from_roster(self):
        found, r = self.gmrs("Bachinski")
        self.assertEqual(found["gmrs_missing"].new, "WRBB222")
        self.assertEqual(r.gmrs, "WRBB222")

    def test_expired(self):
        found, r = self.gmrs("Barchiesi")
        self.assertEqual(found["gmrs_not_active"].new, "Expired")
        self.assertEqual(r.gmrs, "WRCC333")

    def test_not_found(self):
        self.assertIn("gmrs_not_found", self.gmrs("Dorsey")[0])

    def test_someone_else(self):
        found, r = self.gmrs("Evans")
        self.assertEqual(found["gmrs_name_differs"].new, "Zed Stranger")
        self.assertEqual(r.gmrs, "WREE555")

    def test_family_share(self):
        self.assertEqual(self.gmrs("Poland", "Harold")[0], {})
        self.assertEqual(self.gmrs("Poland", "Ginger")[0], {})

    def test_expiring(self):
        self.assertEqual(self.gmrs("Quinn")[0]["gmrs_expiring"].note, "2027-01-15")

    def test_new_call(self):
        found, r = self.gmrs("Ross")
        self.assertEqual((found["gmrs_changed"].old, found["gmrs_changed"].new), ("WROLD88", "WRNEW99"))
        self.assertEqual(r.gmrs, "WRNEW99")

    def test_report_and_roster(self):
        md = report.markdown(self.results)
        self.assertIn("**Lee Ross**: new GMRS call sign WROLD88 → WRNEW99", md)
        self.assertIn("**Eric Bachinski** (KC3QBT): roster has no GMRS call; FCC shows WRBB222", md)
        self.assertIn("**Bob Evans**: GMRS WREE555 is licensed to Zed Stranger", md)
        lines = report.roster_csv(self.results, self.headings).splitlines()
        self.assertEqual(lines[2], "2,Bachinski,Eric,KC3QBT,WRBB222,General,")
        self.assertEqual(lines[13], "13,Ross,Lee,KC3NEW,WRNEW99,Technician,")

    def test_state_keeps_gmrs(self):
        state = compare.new_state(self.results, today=TODAY)
        self.assertEqual(state["ross|lee"]["gmrs"], "WRNEW99")
        self.assertNotIn("gmrs", state["barchiesi|stephen"])


class FindingsJsonTest(unittest.TestCase):
    def test_document(self):
        members, headings, results = run()
        doc = json.loads(report.findings_json(results, headings, data_date="2026-12-20", generated="X"))
        self.assertEqual(doc["version"], 1)
        self.assertEqual(doc["counts"], {"members": 14, "updates": 8, "checks": 11})
        texts = {i["text"]: i for i in doc["items"]}
        item = texts["Stephen Barchiesi: new call sign KB3IVK → W3SB"]
        self.assertEqual(item["section"], "update")
        self.assertEqual(item["fcc_url"], compare.ULS_LICENSE_URL.format(usi="4"))
        self.assertIn("Carl Fry: KC3NONE isn't in the FCC amateur license data", texts)
        self.assertEqual(texts["Carl Fry: KC3NONE isn't in the FCC amateur license data"]["fcc_url"], "")
        self.assertEqual(doc["not_checked"], ["Cathy Hart"])
        edits = {(e["last"], e["column"]): e for e in doc["edits"]}
        self.assertEqual(edits[("Barchiesi", "Call")], {"group": "call", "row": 3, "last": "Barchiesi", "first": "Stephen",
                                                         "column": "Call", "from": "KB3IVK", "to": "W3SB"})
        self.assertEqual((edits[("Ives", "Category")]["from"], edits[("Ives", "Category")]["to"]),
                         ("Technitian", "Technician"))
        self.assertEqual(edits[("Ross", "GMRS")]["to"], "WRNEW99")
        self.assertEqual(edits[("Ross", "GMRS")]["group"], "gmrs")
        self.assertEqual(edits[("Ives", "Category")]["group"], "spelling")
        self.assertEqual(edits[("Barchiesi", "Category")]["group"], "class")
        self.assertEqual(edits[("Ross", "Category")]["group"], "class")
        self.assertEqual(edits[("Ross", "Category")]["from"], "")
        # A call now held by someone else is never an edit.
        self.assertNotIn(("Gage", "Call"), edits)
        # The FCC's spelling of a name is offered, not put in roster.csv.
        self.assertEqual(edits[("Mathews", "Last")], {"group": "name", "row": 14, "last": "Mathews", "first": "Bill",
                                                       "column": "Last", "from": "Mathews", "to": "Matthews"})
        self.assertIn(",Mathews,Bill,", report.roster_csv(results, headings))

    def test_name_case(self):
        self.assertEqual(compare.cased_like("Mathews", "MATTHEWS"), "Matthews")
        self.assertEqual(compare.cased_like("DeGusipe", "DEGUSSIPE"), "DeGussipe")
        self.assertEqual(compare.cased_like("McKinney", "MCKINNY"), "McKinny")
        self.assertEqual(compare.cased_like("Linder", "LINDNER"), "Lindner")
        self.assertEqual(compare.cased_like("Conner", "Connor"), "Connor")


class CliTest(unittest.TestCase):
    def test_end_to_end(self):
        with tempfile.TemporaryDirectory() as tmp:
            uls_path = os.path.join(tmp, "l_amat.zip")
            with open(uls_path, "wb") as f:
                f.write(make_zip(LICENSES).read())
            roster_path = os.path.join(tmp, "roster.html")
            with open(roster_path, "w", encoding="utf-8") as f:
                f.write(ROSTER_HTML)
            state_path = os.path.join(tmp, "data", "members.json")
            with open(os.path.join(tmp, "seed.json"), "w") as f:
                json.dump({"members": STATE}, f)
            os.makedirs(os.path.dirname(state_path))
            os.replace(os.path.join(tmp, "seed.json"), state_path)
            gmrs_path = os.path.join(tmp, "l_gmrs.zip")
            with open(gmrs_path, "wb") as f:
                f.write(make_zip(GMRS, gmrs=True).read())
            out = os.path.join(tmp, "out")
            code = cli.main(["--uls", uls_path, "--gmrs", gmrs_path, "--roster-file", roster_path,
                             "--state", state_path, "--write-state", "--out", out])
            self.assertEqual(code, 0)
            summary = json.load(open(os.path.join(out, "summary.json")))
            self.assertEqual(summary, {"members": 14, "updates": 8, "checks": 11})
            saved = json.load(open(state_path))["members"]
            self.assertEqual(saved["dorsey|ann"]["call"], "AD3NEW")
            # Ginger is listed under Harold's call: she must not keep his FRN.
            self.assertNotIn("poland|ginger", saved)
            self.assertIn("poland|harold", saved)
            self.assertTrue(os.path.exists(os.path.join(out, "roster.html")))
            self.assertEqual(json.load(open(os.path.join(out, "findings.json")))["counts"]["updates"], 8)


if __name__ == "__main__":
    unittest.main()
