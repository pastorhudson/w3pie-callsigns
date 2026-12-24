# W3PIE call sign check

Keeps the W3PIE (Uniontown Amateur Radio Club) membership roster in step with
the FCC. Every Monday a GitHub Action reads the roster on w3pie.org, compares
each member with the FCC's amateur license data, and tells you what changed:

- a member who has a **new call sign** (vanity or sequential change)
- a member who **upgraded** (Technician → General → Extra)
- a license that has **expired or been canceled**, or **expires within 90 days**
- a roster call sign that **isn't in the FCC data**, or is now held by
  **someone with a different name** (the call was probably reissued)
- **GMRS calls** in the roster's GMRS column: expired, expiring, not found,
  licensed to someone else, renewed under a new call, or missing from the
  roster when the member holds one
- members whose Category is **Silent Key** (or SK) are listed but not checked
- members who **share a call sign** on the roster, small spelling slips in
  the Category column, and last names the FCC spells a little differently

Nothing on w3pie.org is changed. The results come back two ways:

1. **An issue in this repository** labeled `roster-check`, listing every change
   with a link to the FCC license page. When a later week finds something new,
   the issue is updated and gets a comment listing just the new items. When a
   week finds nothing to change, the issue is closed.
2. **The updated roster** as [`data/roster.csv`](data/roster.csv) in this
   repository, refreshed by every scheduled or manual run, with the changes
   above applied. `roster.html` (a table to paste into the roster page) is in
   the run's `roster-check` download on the Actions tab.

## Getting an email when something new turns up

Anyone with a GitHub account (the webmaster, for example) can get these by
email: open this repository, choose **Watch → Custom**, tick **Issues**, and
press **Apply**. GitHub then emails them when the check opens the issue and
each time it comments with new items. Editing the issue's list doesn't send
email, which is why new items always come as a comment. Weeks with nothing new
send nothing. Make sure **Email** is on under GitHub's Settings →
Notifications → Watching.

## The W3PIE Roster Manager plugin (on w3pie.org)

The plugin was called W3PIE Roster Check until release 2026.12.24.7. Its
folder and zip are still named `w3pie-roster-check`, so updates and settings
carry on as before.

The FCC files are too big for shared hosting, so the weekly check stays on
GitHub and saves its results in `data/findings.json`. The WordPress plugin in
`wordpress/w3pie-roster-check/` fetches that file twice a day and:

- keeps a **private page, "AA Roster Changes"** (the AA sorts it first in the
  Pages list), that only signed-in editors and
  administrators can see, listing the latest results with new items marked
  **New**. The plugin makes the page itself and keeps it private. You can
  rename it; the plugin only renames a page still called "Roster Changes".
- links the updated `data/roster.csv` (view on GitHub or download) on that
  page and on Tools → Roster Manager.
- adds **Tools → Roster Manager**, which shows the same list, fetches new results
  on demand, and lists the changes for the roster page (call sign, class, GMRS)
  with a tick box each (nothing is ticked to start with). **Tick all** and **Untick all** set every box, and a
  box for each kind of change (new call signs, license class changes, GMRS
  calls, spelling fixes, name corrections) ticks or unticks all of that kind.
  **Name corrections** offer the FCC's spelling of a last name that is a
  letter or two off ("Mathews" → "Matthews"), in the roster's style of
  capitals. The FCC is sometimes the one that's wrong, so they're never
  ticked for you and aren't put into `data/roster.csv`.
  **Apply ticked changes** edits just those cells of the
  roster table. A cell is changed only while it still holds the value the check
  saw, and the page keeps a revision so it can be undone. Nothing changes on
  the roster page until someone presses the button.
- **Add a member**: a form with a field for each roster column adds a row in
  alphabetical order and renumbers the # column. The next weekly check verifies
  the new member's call sign and class.
- **Mark a silent key**: pick a member and their Category becomes "Silent Key".
  They stay on the roster, and the weekly check stops checking their license
  (it lists them as silent keys instead). Every change keeps a page revision.
- **Fix a name**: pick a member, and their Last and First names fill in to be
  corrected and saved. Nothing changes if their row now shows another call
  sign, or if the new name is already someone else's on the roster.
- **Remove a member**: pick a member, tick "Yes, remove this member" and
  confirm; their row comes off the roster page and the # column is renumbered.
  If their row changed since the screen was drawn (another call sign), nothing
  is removed. Undo it from the page's Revisions.
- **Print roster (PDF)**: a handout of the roster page as it is now, in the
  style of the printed W3PIE Crossword: a masthead with the club's name, logo
  and member count, then every column but # in a ruled table over as many
  pages as needed, with silent keys listed together at the end. The club name,
  call sign, place and logo come from W3PIE Games' print settings when that
  plugin is installed, otherwise from the site's name, logo or icon.

Install: download `w3pie-roster-check-<date>.zip` from this repository's
Releases, then Plugins → Add New Plugin → Upload Plugin. Later versions show up
on the Plugins screen as updates. After updating or applying, purge the
LiteSpeed cache if the page doesn't look changed.

Settings (Tools → Roster Manager, administrators): the roster page (defaults to
the page at `/membership-roster/`) and the results file address.

## Where the data comes from

The FCC publishes the whole amateur license database every Sunday at
`https://data.fcc.gov/download/pub/uls/complete/l_amat.zip`. The check reads three
of its files:

| File | What we use |
|---|---|
| `HD.dat` | call sign, license status, grant and expiry dates |
| `EN.dat` | licensee name and FRN (FCC Registration Number) |
| `AM.dat` | operator class, previous call sign and previous class |

GMRS licenses come from the FCC's separate GMRS file,
`https://data.fcc.gov/download/pub/uls/complete/l_gmrs.zip` (its `HD.dat` and
`EN.dat`). A member is tied to a GMRS license by the FRN on their amateur
license, or by the roster's GMRS call when the license is in their last name.
A GMRS license covers the holder's family, so family members listed under one
GMRS call are fine. If the GMRS file can't be downloaded, the amateur check
still runs and the report says GMRS wasn't checked.

A licensee keeps the same FRN when they get a new call sign, and a new license
records the call sign it replaced. The check uses both to follow a member from
their old call to the new one. Each member's FRN is saved in
`data/members.json` after a run, so a member can still be found after the old
call drops out of the FCC data. A call sign that now belongs to someone with a
different last name is reported, never applied.

No account or API key is needed. Per-call lookup sites (callook.info, HamDB,
QRZ) can't search by FRN, which is what finds a changed call, so the bulk file
is the better fit.

## Roster format

The roster page needs a table with a heading row that includes **Call** and
either **Last**/**First** or **Name**. A **Category** (or **Class**) column is
checked against the license class, and a **GMRS** column against the FCC's GMRS
licenses. Other columns (#, Anniversary) are
kept as they are in the updated roster.

To check a different page, set a repository variable named `ROSTER_URL`
(Settings → Secrets and variables → Actions → Variables). If the website ever
blocks GitHub, commit the roster as `roster.csv` with the same headings and the
check will use that file instead.

## Running it

- **Every Monday** at 14:00 UTC, automatically.
- **Any time**: Actions → Roster check → Run workflow.
- **Pull requests** run the tests and a report-only check (no issue, nothing saved).

On your own computer (Python 3.10 or newer, nothing to install):

```sh
curl -fLo l_amat.zip https://data.fcc.gov/download/pub/uls/complete/l_amat.zip
curl -fLo l_gmrs.zip https://data.fcc.gov/download/pub/uls/complete/l_gmrs.zip
python -m w3pie_callsigns --uls l_amat.zip --gmrs l_gmrs.zip \
  --roster-url https://w3pie.org/index.php/membership-roster/ --out out
python -m unittest
```

## Privacy

Everything used is public: the roster page and the FCC license data. The
saved `data/members.json` holds each member's name, call sign, class, FRN and
license dates, but no addresses. This repository is public, so anyone can
read that file. Make the repository private if you'd rather it weren't.
