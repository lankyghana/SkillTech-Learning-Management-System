#!/usr/bin/env python3
"""
complexity_proxies.py - read-only complexity / functional-size proxies per commit.

Companion to measure_versions.py (re-uses its SOURCE FILE classification, so the
same exclusions apply). Reads Git objects only; never checks anything out.

IMPORTANT: no real complexity tool (cyclomatic complexity, cognitive complexity,
coupling analysers) is available for this mixed TS/PHP/SQL history, so these are
CRUDE, TEXT-LEVEL PROXIES, not validated complexity measurements:

  branch_tokens_per_kloc   count of branching tokens (if, else if, elseif, for, foreach,
                           while, case, catch, &&, ||, ??, ternary '?') per 1000 non-blank
                           lines, over frontend (ts/tsx) and backend (php) code. Computed
                           on raw text, so tokens inside comments/strings are included.
  imports_per_file         mean number of `import ... from` statements per TS/TSX file
                           (frontend) / `use X;` statements per PHP file (backend):
                           a fan-out / coupling proxy.
  mean_file_loc, median_file_loc, max_file_loc, files_over_300   size distribution
                           (non-blank lines) over counted source files, excluding *.d.ts
                           and test files. (src/types/database.ts is hand-maintained
                           type source and is therefore NOT excluded.)
  fe_routes                number of `path="..."` attributes in src/App.tsx
                           ("N/A" if App.tsx is empty/absent at that commit: routes cannot be
                           enumerated from the source snapshot; this is NOT a count of zero).
  api_routes               number of Route::get/post/put/patch/delete/apiResource/
                           resource declarations in backend/routes/api.php.
  db_tables_declared       Supabase era: `CREATE TABLE` statements in supabase/schema.sql;
                           Laravel era: Schema::create(...) calls in backend/database/migrations
                           (net of nothing: tables created, not dropped).

Usage:
  python complexity_proxies.py --repo <repo> --versions versions.tsv --out COMPLEXITY_PROXIES.csv
  python complexity_proxies.py --repo <repo> --series 19bd7d3 --first-parent --out raw/COMPLEXITY_SERIES.csv
"""
import argparse
import csv
import importlib.util
import os
import re
import statistics
import sys
from pathlib import PurePosixPath

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location("mv", os.path.join(HERE, "measure_versions.py"))
mv = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mv)

BRANCH_RE = re.compile(r"\bif\b|\belse\s+if\b|\belseif\b|\bfor\b|\bforeach\b|\bwhile\b|\bcase\b|"
                       r"\bcatch\b|&&|\|\||\?\?|\s\?\s")
TS_IMPORT_RE = re.compile(r"^\s*import\s.+from\s|^\s*import\s+['\"]", re.M)
PHP_USE_RE = re.compile(r"^use\s+[\w\\]+(?:\s+as\s+\w+)?;", re.M)
ROUTE_PATH_RE = re.compile(r'path="')
API_ROUTE_RE = re.compile(r"Route::(get|post|put|patch|delete|apiResource|resource)\b")
SQL_TABLE_RE = re.compile(r"create\s+table", re.I)
SCHEMA_CREATE_RE = re.compile(r"Schema::create\(")


class Cache:
    def __init__(self, repo):
        self.br = mv.BlobReader(repo)
        self.c = {}

    def text(self, sha):
        return self.br.read(sha).decode("utf-8", errors="replace")

    def per_blob(self, sha, path):
        k = (sha, path.endswith(".php"))
        if k not in self.c:
            t = self.text(sha)
            self.c[k] = (
                sum(1 for l in t.splitlines() if l.strip()),
                len(BRANCH_RE.findall(t)),
                len(PHP_USE_RE.findall(t)) if path.endswith(".php") else len(TS_IMPORT_RE.findall(t)),
            )
        return self.c[k]


def proxies(repo, sha, cache):
    entries = {}
    for line in mv.git(repo, "ls-tree", "-r", "-z", sha).split("\0"):
        if not line:
            continue
        meta, path = line.split("\t", 1)
        mode, typ, obj = meta.split()
        if typ == "blob":
            entries[path] = obj
    sizes, fe_bt = [], [0, 0, 0, 0]  # loc, branch, imports, files  (frontend ts/tsx)
    be_bt = [0, 0, 0, 0]             # (backend php)
    big = []
    for path, obj in entries.items():
        c = mv.classify(path)
        if not c:
            continue
        area, is_test = c
        ext = PurePosixPath(path).suffix.lower()
        loc, br, imp = cache.per_blob(obj, path)
        if not is_test and not path.endswith(".d.ts"):
            sizes.append(loc)
            big.append((loc, path))
        if is_test:
            continue
        if ext in (".ts", ".tsx") and area == "frontend":
            for i, v in enumerate((loc, br, imp, 1)):
                fe_bt[i] += v
        elif ext == ".php" and area == "backend_laravel" and "/database/migrations/" not in path \
                and not path.startswith("backend/config/"):
            for i, v in enumerate((loc, br, imp, 1)):
                be_bt[i] += v
    big.sort(reverse=True)
    out = {
        "mean_file_loc": round(statistics.mean(sizes), 1) if sizes else 0,
        "median_file_loc": statistics.median(sizes) if sizes else 0,
        "max_file_loc": big[0][0] if big else 0,
        "max_file": big[0][1] if big else "",
        "files_over_300": sum(1 for s in sizes if s > 300),
        "fe_branch_tokens_per_kloc": round(1000 * fe_bt[1] / fe_bt[0], 1) if fe_bt[0] else 0,
        "be_branch_tokens_per_kloc": round(1000 * be_bt[1] / be_bt[0], 1) if be_bt[0] else 0,
        "fe_imports_per_file": round(fe_bt[2] / fe_bt[3], 2) if fe_bt[3] else 0,
        "be_use_per_file": round(be_bt[2] / be_bt[3], 2) if be_bt[3] else 0,
    }
    app = entries.get("src/App.tsx")
    # An empty or absent App.tsx does not allow route enumeration: report "N/A", not 0 (0 would read as
    # "no routes"; the file is merely unusable as a measurement source).
    app_text = cache.text(app) if app else ""
    out["fe_routes"] = len(ROUTE_PATH_RE.findall(app_text)) if app_text.strip() else "N/A"
    api = entries.get("backend/routes/api.php")
    out["api_routes"] = len(API_ROUTE_RE.findall(cache.text(api))) if api else 0
    tables = 0
    if "supabase/schema.sql" in entries:
        tables += len(SQL_TABLE_RE.findall(cache.text(entries["supabase/schema.sql"])))
    for p, o in entries.items():
        if p.startswith("backend/database/migrations/") and p.endswith(".php"):
            tables += len(SCHEMA_CREATE_RE.findall(cache.text(o)))
    out["db_tables_declared"] = tables
    return out


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--repo", default=".")
    ap.add_argument("--versions")
    ap.add_argument("--series")
    ap.add_argument("--first-parent", action="store_true")
    ap.add_argument("--out", required=True)
    a = ap.parse_args()
    cache = Cache(a.repo)
    if a.versions:
        targets = [tuple(l.rstrip("\n").split("\t")[:2]) for l in open(a.versions, encoding="utf-8")
                   if l.strip() and not l.startswith("#")]
    elif a.series:
        extra = ["--first-parent"] if a.first_parent else ["--topo-order"]
        shas = mv.git(a.repo, "rev-list", "--reverse", *extra, a.series).split()
        targets = [("C%03d" % (i + 1), s) for i, s in enumerate(shas)]
    else:
        sys.exit("need --versions or --series")
    rows = []
    for lab, sha in targets:
        h = mv.git(a.repo, "rev-parse", sha).strip()
        r = {"label": lab, "sha": h[:7]}
        r.update(proxies(a.repo, h, cache))
        rows.append(r)
        print("proxied", lab, h[:7], file=sys.stderr)
    with open(a.out, "w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, fieldnames=list(rows[0].keys()))
        w.writeheader()
        w.writerows(rows)


if __name__ == "__main__":
    main()
