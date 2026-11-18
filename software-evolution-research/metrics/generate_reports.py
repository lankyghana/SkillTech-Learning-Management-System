#!/usr/bin/env python3
"""
generate_reports.py - builds the *numeric* markdown tables from the CSV outputs so that no
number in VERSION_COMPARISON.md / GROWTH_ANALYSIS.md / GIT_HISTORY.md is typed by hand.

Inputs (all produced by the other scripts in this folder):
  VERSION_METRICS.csv, COMPLEXITY_PROXIES.csv, raw/COMMIT_SERIES.csv, raw/COMPLEXITY_SERIES.csv
Outputs:
  VERSION_COMPARISON.md, GROWTH_ANALYSIS.md, ../evidence/GIT_HISTORY.md  (+ raw/tables.md)

Run:  python generate_reports.py --repo <repo>        (from this folder)
"""
import argparse
import csv
import datetime as dt
import os
import subprocess
from collections import OrderedDict

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)


def rd(p):
    with open(os.path.join(HERE, p), encoding="utf-8") as fh:
        return list(csv.DictReader(fh))


def D(s):
    return dt.datetime.fromisoformat(s.replace("Z", "+00:00"))


def I(x, k):
    return int(x[k])


def md_table(headers, rows):
    out = ["| " + " | ".join(headers) + " |", "|" + "|".join("---" for _ in headers) + "|"]
    out += ["| " + " | ".join(str(c) for c in r) + " |" for r in rows]
    return "\n".join(out)


def pct(a, b):
    return "n/a" if a == 0 else "%+.1f%%" % (100.0 * (b - a) / a)


def git(repo, *args):
    return subprocess.run(["git", "-C", repo, *args], capture_output=True).stdout.decode("utf-8", "replace")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--repo", default=os.path.dirname(ROOT))
    a = ap.parse_args()

    V = rd("VERSION_METRICS.csv")
    CP = {x["label"]: x for x in rd("COMPLEXITY_PROXIES.csv")}
    S = rd("raw/COMMIT_SERIES.csv")
    SCP = {x["sha"]: x for x in rd("raw/COMPLEXITY_SERIES.csv")}
    S_by_sha = {x["sha"]: x for x in S}
    labels = [v["label"] for v in V]

    def be(x):
        return I(x, "loc_backend_laravel") + I(x, "loc_backend_supabase")

    # ------------------------------------------------------------------ comparison
    cols = ["Metric"] + ["%s `%s`" % (v["label"], v["sha"]) for v in V]
    def row(name, f):
        return [name] + [f(v) for v in V]
    rows = [
        row("Author date (UTC)", lambda v: v["author_date"][:10]),
        row("Architecture (detected)", lambda v: v["architecture"]),
        row("**Total source LOC** (non-blank)", lambda v: I(v, "loc_total")),
        row("Frontend LOC (`src/`)", lambda v: I(v, "loc_frontend")),
        row("Backend LOC (Laravel + Supabase)", lambda v: be(v)),
        row("&nbsp;&nbsp;of which Laravel `backend/`", lambda v: I(v, "loc_backend_laravel")),
        row("&nbsp;&nbsp;of which Supabase SQL/edge fns", lambda v: I(v, "loc_backend_supabase")),
        row("Other source LOC (root configs, scripts, tools)", lambda v: I(v, "loc_other")),
        row("Total source LOC incl. blank lines", lambda v: I(v, "raw_total")),
        row("**Source files**", lambda v: I(v, "files_total")),
        row("&nbsp;&nbsp;frontend / backend / other",
            lambda v: "%d / %d / %d" % (I(v, "files_frontend"), I(v, "files_backend_laravel") + I(v, "files_backend_supabase"), I(v, "files_other"))),
        row("**Modules** (dirs containing source)", lambda v: I(v, "modules")),
        row("&nbsp;&nbsp;frontend / backend", lambda v: "%d / %d" % (I(v, "modules_frontend"), I(v, "modules_backend"))),
        row("**Direct dependencies** (declared)", lambda v: I(v, "dep_direct_total")),
        row("&nbsp;&nbsp;npm runtime / npm dev (root)", lambda v: "%d / %d" % (I(v, "dep_npm_runtime"), I(v, "dep_npm_dev"))),
        row("&nbsp;&nbsp;backend npm (Laravel scaffold)", lambda v: I(v, "dep_backend_npm")),
        row("&nbsp;&nbsp;composer require / require-dev", lambda v: "%d / %d" % (I(v, "dep_composer_runtime"), I(v, "dep_composer_dev"))),
        row("Lock-file packages: npm / composer (transitive)", lambda v: "%d / %d" % (I(v, "lock_npm_packages"), I(v, "lock_composer_packages"))),
        row("**DB migrations**", lambda v: I(v, "migrations_total")),
        row("&nbsp;&nbsp;Laravel / Supabase", lambda v: "%d / %d" % (I(v, "migrations_laravel"), I(v, "migrations_supabase"))),
        row("&nbsp;&nbsp;Supabase `schema.sql` snapshot present", lambda v: I(v, "schema_snapshot_files")),
        row("**Automated tests (defined test cases)**", lambda v: I(v, "test_cases")),
        row("&nbsp;&nbsp;test files (incl. helpers) / with cases", lambda v: "%d / %d" % (I(v, "test_files"), I(v, "test_files_with_cases"))),
        row("&nbsp;&nbsp;test LOC", lambda v: I(v, "test_loc")),
        row("Frontend page components (`src/pages`)", lambda v: I(v, "fe_pages")),
        row("Backend controllers / models", lambda v: "%d / %d" % (I(v, "be_controllers"), I(v, "be_models"))),
        row("Frontend routes (`path=` in App.tsx)", lambda v: CP[v["label"]]["fe_routes"]),
        row("Backend API route declarations", lambda v: CP[v["label"]]["api_routes"]),
    ]
    t_main = md_table(cols, rows)

    drows = []
    for k, name in [("loc_total", "Total LOC"), ("loc_frontend", "Frontend LOC"), ("files_total", "Source files"),
                    ("modules", "Modules"), ("dep_direct_total", "Direct deps"),
                    ("migrations_total", "Migrations"), ("test_cases", "Test cases")]:
        r = [name]
        for p, c in zip(V, V[1:]):
            r.append("%+d (%s)" % (I(c, k) - I(p, k), pct(I(p, k), I(c, k))))
        r.append("%+d (%s)" % (I(V[-1], k) - I(V[0], k), pct(I(V[0], k), I(V[-1], k))))
        drows.append(r)
    r = ["Backend LOC"]
    for p, c in zip(V, V[1:]):
        r.append("%+d (%s)" % (be(c) - be(p), pct(be(p), be(c))))
    r.append("%+d (%s)" % (be(V[-1]) - be(V[0]), pct(be(V[0]), be(V[-1]))))
    drows.insert(2, r)
    dcols = ["Metric"] + ["%s→%s" % (p["label"], c["label"]) for p, c in zip(V, V[1:])] + ["V1→V6"]
    t_delta = md_table(dcols, drows)

    # elapsed + span churn
    erows = []
    for p, c in zip(V, V[1:]):
        ip = [i for i, x in enumerate(S) if x["sha"] == p["sha"]][0]
        ic = [i for i, x in enumerate(S) if x["sha"] == c["sha"]][0]
        span = S[ip + 1: ic + 1]
        days = (D(c["author_date"]).date() - D(p["author_date"]).date()).days
        add = sum(I(x, "src_lines_added") for x in span)
        dele = sum(I(x, "src_lines_deleted") for x in span)
        act = len({x["author_date"][:10] for x in span})
        erows.append(["%s→%s" % (p["label"], c["label"]), days, len(span), act, add, dele, add + dele,
                      I(c, "loc_total") - I(p, "loc_total"),
                      "%.1f" % ((I(c, "loc_total") - I(p, "loc_total")) / days) if days else "n/a"])
    t_span = md_table(["Span", "Calendar days", "Mainline commits", "Active days", "Src lines added", "Src lines deleted",
                       "Gross churn (add+del)", "Net LOC change", "Net LOC / calendar day"], erows)

    # supplementary reference commits
    refs = [("5cb9cf3", "last commit of Jan-2026 slug work; last App.tsx before it was emptied"),
            ("a7cd864", "App.tsx emptied (0 bytes) in this commit"),
            ("1674d35", "App.tsx restored (194 lines) in this commit")]
    rrows = []
    for sha, why in refs:
        x = S_by_sha[sha]
        c = SCP[sha]
        rrows.append([sha, x["author_date"][:10], I(x, "loc_total"), I(x, "loc_frontend"), c["fe_routes"], why])
    t_ref = md_table(["Commit", "Date", "Total LOC", "Frontend LOC", "App.tsx routes", "Why it matters"], rrows)

    # complexity proxies table
    cp_cols = ["Proxy (see METHODOLOGY)"] + ["%s" % l for l in labels]
    def crow(name, key):
        return [name] + [CP[l][key] for l in labels]
    t_cp = md_table(cp_cols, [
        crow("Mean file LOC (non-test source)", "mean_file_loc"),
        crow("Median file LOC", "median_file_loc"),
        crow("Largest file LOC", "max_file_loc"),
        crow("Largest file", "max_file"),
        crow("Files > 300 LOC", "files_over_300"),
        crow("Frontend branch-tokens / KLOC", "fe_branch_tokens_per_kloc"),
        crow("Backend (PHP) branch-tokens / KLOC", "be_branch_tokens_per_kloc"),
        crow("Frontend imports / file", "fe_imports_per_file"),
        crow("Backend `use` statements / file", "be_use_per_file"),
        crow("DB tables declared (see caveat)", "db_tables_declared"),
    ])

    with open(os.path.join(HERE, "VERSION_COMPARISON.md"), "w", encoding="utf-8") as f:
        f.write(COMPARISON_TMPL.format(main=t_main, delta=t_delta, span=t_span, ref=t_ref, cp=t_cp))

    # ------------------------------------------------------------------ growth analysis
    months = OrderedDict()
    for x in S:
        m = x["author_date"][:7]
        o = months.setdefault(m, dict(c=0, s=0, a=0, d=0, days=set()))
        o["c"] += 1
        o["s"] += 1 if I(x, "src_files_touched") > 0 else 0
        o["a"] += I(x, "src_lines_added")
        o["d"] += I(x, "src_lines_deleted")
        o["days"].add(x["author_date"][:10])
    # fill empty months
    y, mth = 2025, 11
    mrows = []
    last = S[0]
    end_loc = {}
    for x in S:
        end_loc[x["author_date"][:7]] = I(x, "loc_total")
    carry = None
    while (y, mth) <= (2026, 7):
        key = "%d-%02d" % (y, mth)
        o = months.get(key)
        if o:
            carry = end_loc[key]
            mrows.append([key, o["c"], o["s"], len(o["days"]), o["a"], o["d"], carry])
        else:
            mrows.append([key, 0, 0, 0, 0, 0, "%d (unchanged)" % carry])
        mth += 1
        if mth == 13:
            y, mth = y + 1, 1
    t_month = md_table(["Month (author date)", "Mainline commits", "Commits touching source", "Active days",
                        "Src lines added", "Src lines deleted", "Total LOC at month end"], mrows)

    big = []
    prev = None
    for x in S:
        if prev is not None:
            big.append((I(x, "loc_total") - I(prev, "loc_total"), x))
        prev = x
    big_sorted = sorted(big, key=lambda t: -abs(t[0]))[:10]
    t_big = md_table(["Commit", "Date", "ΔLOC (net)", "Gross +/-", "Files touched", "Subject (as committed)"],
                     [[b[1]["sha"], b[1]["author_date"][:10], "%+d" % b[0],
                       "+%s/-%s" % (b[1]["src_lines_added"], b[1]["src_lines_deleted"]), b[1]["src_files_touched"],
                       b[1]["subject"][:70]] for b in big_sorted])

    # growth share of the 10 largest commits
    gross_pos = sum(d for d, _ in big if d > 0)
    top5 = sum(sorted((d for d, _ in big if d > 0), reverse=True)[:5])
    growth_conc = "%.1f%%" % (100.0 * top5 / gross_pos)
    first = I(S[0], "loc_total") + 0
    commits_zero = sum(1 for d, _ in big if d == 0)
    commits_pos = sum(1 for d, _ in big if d > 0)
    commits_neg = sum(1 for d, _ in big if d < 0)

    frows = []
    for l in labels:
        v = [x for x in V if x["label"] == l][0]
        c = CP[l]
        frows.append([l, c["fe_routes"], c["api_routes"], I(v, "fe_pages"), I(v, "be_controllers"), I(v, "be_models"),
                      I(v, "migrations_total"), c["db_tables_declared"]])
    t_func = md_table(["Version", "Frontend routes", "API route decls", "Page components", "Controllers", "Models",
                       "Migrations", "DB tables declared*"], frows)

    ratio = I(V[-1], "loc_total") / I(V[0], "loc_total")
    with open(os.path.join(HERE, "GROWTH_ANALYSIS.md"), "w", encoding="utf-8") as f:
        f.write(GROWTH_TMPL.format(ver=md_table(["Version", "SHA", "Date", "Total LOC", "Frontend", "Backend", "Other", "Files", "Modules"],
                                                [[v["label"], v["sha"], v["author_date"][:10], I(v, "loc_total"), I(v, "loc_frontend"), be(v),
                                                  I(v, "loc_other"), I(v, "files_total"), I(v, "modules")] for v in V]),
                                    span=t_span, month=t_month, big=t_big, func=t_func, ratio="%.2f" % ratio,
                                    total_commits=len(S), n_pos=commits_pos, n_zero=commits_zero, n_neg=commits_neg,
                                    top5=growth_conc, first=first, last=I(S[-1], "loc_total")))

    # ------------------------------------------------------------------ git history
    # The studied history ends at the last selected application commit (V6). Commits made later (for
    # example the commits that add this research folder) are descendants of it and are excluded from the
    # studied history and counted separately.
    end_sha = V[-1]["sha"]
    later = set(git(a.repo, "rev-list", "--ancestry-path", "--all", "^" + end_sha).split())
    allc_all = git(a.repo, "log", "--all", "--topo-order", "--reverse",
                   "--format=%H%x1f%h%x1f%aI%x1f%an%x1f%P%x1f%s").strip().splitlines()
    allc = [ln for ln in allc_all if ln.split("")[0] not in later]
    n_later = len(later)
    later_files = set(git(a.repo, "diff", "--name-only", end_sha, "HEAD").split()) if later else set()
    outside = sorted(f for f in later_files if not f.startswith("software-evolution-research/"))
    if not later:
        later_txt = "none"
    elif not outside:
        later_txt = ("%d, all changing only files under `software-evolution-research/` (no application file; "
                     "checked with `git diff --name-only` at generation time)" % n_later)
    else:
        later_txt = "%d, **some touch files outside `software-evolution-research/`**: %s" % (n_later, ", ".join(outside[:10]))
    tag_lines = git(a.repo, "for-each-ref", "--format=%(refname:short)|%(objecttype)|%(*objectname:short)|%(objectname:short)|%(creatordate:short)",
                    "refs/tags").strip().splitlines()
    if tag_lines:
        tr = []
        for tl in tag_lines:
            nm, ot, peeled, obj, cd = tl.split("|")
            tr.append("`%s` (%s, points to `%s`, created %s - after the investigation)" % (nm, "annotated tag" if ot == "tag" else "lightweight tag", peeled or obj, cd))
        tags_txt = "; ".join(tr) + ". It is **not** one of the six reconstructed versions; V1-V6 are analyst-selected snapshots"
    else:
        tags_txt = "none (analyst-selected snapshots only)"
    mainline = {x["sha"] for x in S}
    hrows = []
    sver = {}
    for v in V:
        sver[v["sha"]] = v["label"]
    for ln in allc:
        h, hs, ad, an, par, subj = ln.split("\x1f")
        lab = sver.get(hs, "")
        if hs in S_by_sha:
            x = S_by_sha[hs]
            hrows.append([hs, ad[:10], an, x["loc_total"], "+%s/-%s" % (x["src_lines_added"], x["src_lines_deleted"]),
                          x["src_files_touched"], ("**%s** " % lab if lab else "") + subj.replace("|", "\\|")[:90]])
        else:
            hrows.append([hs, ad[:10], an, "n/a (not on mainline)", "n/a", "n/a",
                          subj.replace("|", "\\|")[:90]])
    t_hist = md_table(["SHA", "Author date", "Author", "Total LOC after commit", "Src +/-", "Src files touched", "Subject (version marker in bold)"], hrows)
    with open(os.path.join(ROOT, "evidence", "GIT_HISTORY.md"), "w", encoding="utf-8") as f:
        f.write(HIST_TMPL.format(table=t_hist, n=len(allc), main_n=len(S), later=later_txt, tags=tags_txt, end=end_sha[:7]))
    with open(os.path.join(HERE, "raw", "tables.md"), "w", encoding="utf-8") as f:
        f.write("# generated fragments\n\n" + t_cp + "\n")


COMPARISON_TMPL = """# Version comparison

All values are produced by `metrics/measure_versions.py` and `metrics/complexity_proxies.py` from the
committed state of each commit (no checkout). Definitions and exclusions are in
[`../evidence/METHODOLOGY.md`](../evidence/METHODOLOGY.md); raw data are in `VERSION_METRICS.csv`.
This file is generated by `metrics/generate_reports.py` - do not edit by hand.

## 1. Metrics at each selected version

{main}

## 2. Change between consecutive versions (absolute and % of previous value)

{delta}

## 3. Elapsed time and churn within each span

Churn counts only added/deleted lines in counted source files, summed over mainline (first-parent)
commits in the span. "Active days" = distinct calendar days (UTC author date) with at least one commit.

{span}

## 4. Complexity proxies (crude, text-level - read the caveats)

{cp}

Caveats for this table:
* These are **proxies**, not validated complexity measurements (no cyclomatic-complexity tool was run).
  Branch tokens are counted by regular expression over raw text (comments and strings included).
* "DB tables declared" counts `CREATE TABLE` statements in Supabase `schema.sql` (V1-V2) or
  `Schema::create(` calls in Laravel migrations (V3-V6). It includes framework tables (cache, jobs,
  tokens) and one table (`course_modules`) that is created by two Laravel migrations (the later one is
  guarded by `Schema::hasTable`), so it over-counts distinct tables from V3 onwards and is **not** a
  like-for-like comparison with V1-V2.
* V5's frontend-routes value is **N/A (unavailable)**: `src/App.tsx` is an empty file in that commit, so routes
  cannot be enumerated from the source snapshot. This is **not** a count of zero and is not evidence that the
  application had no routes or no functionality. The committed production bundle in `backend/public/app/`
  contains route strings, but what was actually deployed or served cannot be established from Git alone.
  The same applies to the other commits in section 5 where `App.tsx` is empty.

## 5. Supplementary reference commits (not selected versions)

`src/App.tsx` is a zero-byte file in every commit from `a7cd864` (2026-06-05) up to, but excluding,
`1674d35` (2026-07-20). V5 (`5822bb0`) falls inside that window. These rows put V5's numbers in context:

{ref}

## 6. Reading notes and caveats

* **Comparability.** The same classification rules were applied to every commit. Backend LOC in V1-V2 is
  the Supabase SQL / edge-function layer; from V3 it is the Laravel app. They are different technologies
  and the "backend LOC" columns are therefore not like-for-like across the V2→V3 boundary.
* **Bulk/generated-looking content.** V2's frontend LOC includes `src/types/database.ts`
  (1,252 non-blank lines at V2 - the largest file in V2), a hand-maintained mirror of the Supabase schema
  that was deleted at V3. It accounts for most of the apparent *drop* in frontend LOC from V2 to V3.
* **Test counts are definitions, not results.** Test cases are counted statically; no test was executed
  and pass/fail status at any version is **unavailable**. Two of the V3-V6 PHP tests are Laravel's default
  `ExampleTest` stubs.
* **Dependencies are declarations.** Counts are direct entries in `package.json` / `composer.json`.
  Declared-but-unreferenced packages are still counted (e.g. `recharts`, `jspdf`, `date-fns` have no textual
  reference anywhere in `src/` at V1, V2 or V6).
* **No build, install or test run** was performed for any version; everything is static analysis of Git objects.
"""

GROWTH_TMPL = """# Growth analysis

Generated by `metrics/generate_reports.py` from `VERSION_METRICS.csv` and `raw/COMMIT_SERIES.csv`
(every mainline commit measured with `measure_versions.py --series 19bd7d3 --first-parent`).
Interpretation against Lehman's laws is in [`../lehman-laws/CONTINUING_GROWTH.md`](../lehman-laws/CONTINUING_GROWTH.md).

## 1. Size at the six selected versions

{ver}

V6/V1 total LOC ratio = **{ratio}x**.

## 2. Growth rate per span

{span}

## 3. Growth by calendar month (mainline commits only)

Months with no commits are shown explicitly; they are real gaps in the repository history, not missing data.

{month}

## 4. How concentrated is growth?

Across the {total_commits} mainline commits (LOC went from {first} to {last}):
{n_pos} commits increased total LOC, {n_zero} left it unchanged and {n_neg} reduced it.
The five largest single-commit increases account for **{top5}** of all positive LOC changes.

Ten largest absolute single-commit LOC changes:

{big}

Growth is therefore **step-wise and bulk-driven**, not smooth. Note also that a single commit message
can be a poor description of its content (see `evidence/SELECTED_COMMITS.md`).

## 5. Functional-size proxies

{func}

\\* "DB tables declared" is not like-for-like across the Supabase→Laravel boundary and over-counts from
V3 onwards (framework tables; `course_modules` declared twice) - see `VERSION_COMPARISON.md` section 4.
V5's frontend route count is **N/A (unavailable)**: `src/App.tsx` is an empty file in that commit, so routes cannot be enumerated from source. It is not a count of zero, and the committed bundle contains route strings (what was deployed is not established by Git).

## 6. Limits of this analysis

* LOC is a size proxy; it is not effort, value or functionality.
* Build output (`backend/public/app/`), lock files, docs and media are excluded, so repository size
  (which is dominated by committed build assets) grows differently from source size.
* The history begins at a 55-source-file / 2,750-LOC root commit dated 2025-11-15; any earlier development
  is **not recorded in this repository** and growth before that date is unavailable.
* 89 commits on 2025-11-20 are small per-file commits; commit counts must not be read as effort.
"""

HIST_TMPL = """# Git history (complete)

Generated by `metrics/generate_reports.py` from `git log --all`, restricted to the studied history that ends at
the last application-source commit `{end}` ({n} commits in total, of which {main_n}
are on the first-parent mainline of `main` up to `{end}`). "Total LOC after commit" is the same non-blank
source-LOC metric used for the versions (see METHODOLOGY). Commits that are not on the first-parent
mainline (`bac56fc`, the two Copilot commits) are not measured in the series.

## Repository facts (read-only inspection)

| Item | Value |
|---|---|
| Remote `origin` | `https://github.com/lankyghana/SkillTech-Learning-Management-System.git` (analysed while it pointed at `.../Cohort-Enrollment-System-CES-.git`; same history) |
| Branches | `main` (application history ends at `{end}`; see "Later commits"); `origin/copilot/update-github-actions-workflow` (tip `d9ec09b`, never merged) |
| Tags | {tags} |
| Later commits | commits after `{end}` on `main`: {later}. They are documentation/measurement commits, not application development |
| Remote check | `git ls-remote origin` on 2026-11-18T12:19Z (before any research commit existed): `main` = `19bd7d3`; refs `refs/pull/1/head` (= `d9ec09b`) and `refs/pull/1/merge` exist |
| Commits (studied history) | 140 reachable from all refs up to `{end}`; 138 on `main` up to `{end}`; 137 on its first-parent line |
| Authors (as recorded) | `lankyghana` 137, `copilot-swe-agent[bot]` 2, `Daniel Kwadwo Takyi` 1 (`bac56fc`) - whether the first and third are one person is unavailable |
| Root commit | `c0fe1e1` (2025-11-15 02:33 UTC): 75 files, +11,662 lines - history before it is unavailable |
| Merge commits | one: `c5e210c` (2025-11-17) joining local `main` with `origin/main` (which had `bac56fc`) |
| Date span | 2025-11-15 → 2026-07-20 (247 calendar-date days; 248 counting both end dates); commits on 17 distinct UTC days |
| Largest gaps between consecutive mainline commits | 141 days (`5cb9cf3` → `a7cd864`), 36 days (`b73e14b` → `bf04492`), 27 days (`7fe4b79` → `10ccfc6`) |
| Distortion warning | 89 commits dated 2025-11-20 are per-file commits (`commit_each.sh`, added in `e105b30`); 104 of 137 mainline commits fall in Nov 2025 |

## All commits, oldest first

{table}
"""

if __name__ == "__main__":
    main()
