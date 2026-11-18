#!/usr/bin/env python3
"""
measure_versions.py - reproducible, read-only software-evolution measurements.

Measures the *committed* state of a Git repository at arbitrary commits WITHOUT
checking anything out. It only uses read-only git plumbing (rev-list, ls-tree,
cat-file, diff, log), so the working tree and index are never touched.

Usage (run from anywhere; --repo defaults to the current directory):

  # the six selected historical versions -> VERSION_METRICS.csv + details JSON
  python measure_versions.py --repo <repo> --versions versions.tsv \
         --out VERSION_METRICS.csv --details version_details.json

  # every commit reachable from a ref (time series for the Lehman analysis)
  python measure_versions.py --repo <repo> --series 19bd7d3 --first-parent --out COMMIT_SERIES.csv

versions.tsv is a tab-separated file:  label<TAB>sha   (one per line, '#' = comment)

Metric definitions (all are applied identically to every commit):

  SOURCE FILE   a tracked file whose extension is one of
                .ts .tsx .js .jsx .mjs .cjs .php .sql .css .sh
                and which is NOT excluded (see EXCLUDED below).
  LOC           non-blank physical lines of a SOURCE FILE (comments are counted;
                comment-stripping is language specific and not attempted).
                `*_raw` columns give physical lines including blanks.
  FRONTEND      SOURCE FILES under  src/
  BACKEND       SOURCE FILES under  backend/  (Laravel)  and  supabase/  (SQL +
                edge functions - the Supabase-era backend). Both sub-totals are
                reported separately.
  OTHER         remaining SOURCE FILES (root configs, scripts/, tools/, stray files)
  TOTAL         FRONTEND + BACKEND + OTHER
  TEST          files under __tests__/, *.test.*, *.spec.*, backend/tests/ (also
                counted inside FRONTEND/BACKEND LOC; reported separately as well)
  MODULE        a distinct directory that directly contains >= 1 SOURCE FILE
  DEPENDENCY    direct declarations: package.json dependencies+devDependencies
                (root and backend/), composer.json require+require-dev
                (php and ext-* pseudo-packages excluded). Lock-file package
                counts (transitive) are reported separately.
  MIGRATION     backend/database/migrations/*.php  and  supabase/migrations/*.sql.
                (docs/laravel-migrations/* are documentation templates and are NOT
                counted; supabase/schema.sql is a snapshot, not a migration.)
  TEST CASE     JS/TS: lines starting with it( / test( [.skip/.only allowed];
                PHP: methods named test* or annotated #[Test] / @test.
                Counts are *defined* tests; no test was executed.

EXCLUDED (dependencies, generated files, build outputs, compiled assets):
  node_modules/ vendor/ dist/ build/ coverage/ storage/ (any depth),
  backend/public/app/ (committed Vite build), backend/bootstrap/cache/ (generated),
  docs/ and knowledge/ (documentation, incl. the PHP *template copies* in
  docs/laravel-migrations/),
  *.min.js, *.map, package-lock.json, composer.lock, binary/media files,
  and every non-source extension (.md .json .yml .html .txt ...).
"""
import argparse
import csv
import json
import re
import subprocess
import sys
from collections import defaultdict
from pathlib import PurePosixPath

SRC_EXT = {".ts", ".tsx", ".js", ".jsx", ".mjs", ".cjs", ".php", ".sql", ".css", ".sh"}
EXCLUDED_DIRS = {"node_modules", "vendor", "dist", "build", "coverage", "storage", ".git"}
EXCLUDED_PREFIXES = ("backend/public/app/", "backend/bootstrap/cache/", "docs/", "knowledge/")
EXCLUDED_SUFFIXES = (".min.js", ".map", "package-lock.json", "composer.lock")

JS_TEST_RE = re.compile(r"^\s*(?:it|test)(?:\.(?:skip|only))?\s*\(")
PHP_FUNC_RE = re.compile(r"function\s+(\w+)\s*\(")
PHP_ATTR_RE = re.compile(r"#\[\s*Test\s*\]|@test\b")


def git(repo, *args, text=True):
    r = subprocess.run(["git", "-C", repo, *args], capture_output=True)
    if r.returncode != 0:
        sys.exit("git %s failed: %s" % (" ".join(args), r.stderr.decode(errors="replace")))
    return r.stdout.decode("utf-8", errors="replace") if text else r.stdout


def classify(path):
    """Return None if excluded/non-source, else (area, is_test)."""
    p = PurePosixPath(path)
    if p.suffix.lower() not in SRC_EXT:
        return None
    if any(part in EXCLUDED_DIRS for part in p.parts[:-1]):
        return None
    if path.startswith(EXCLUDED_PREFIXES) or path.endswith(EXCLUDED_SUFFIXES):
        return None
    name = p.name.lower()
    is_test = ("__tests__" in p.parts or ".test." in name or ".spec." in name
               or path.startswith("backend/tests/"))
    if path.startswith("src/"):
        area = "frontend"
    elif path.startswith("backend/"):
        area = "backend_laravel"
    elif path.startswith("supabase/"):
        area = "backend_supabase"
    else:
        area = "other"
    return area, is_test


class BlobReader:
    """Persistent `git cat-file --batch` with a per-blob result cache."""

    def __init__(self, repo):
        self.p = subprocess.Popen(["git", "-C", repo, "cat-file", "--batch"],
                                  stdin=subprocess.PIPE, stdout=subprocess.PIPE)
        self.cache = {}

    def read(self, sha):
        self.p.stdin.write((sha + "\n").encode())
        self.p.stdin.flush()
        header = self.p.stdout.readline().split()
        if len(header) < 3:
            return b""
        size = int(header[2])
        data = self.p.stdout.read(size)
        self.p.stdout.read(1)
        return data

    def stats(self, sha, path):
        key = (sha, PurePosixPath(path).suffix.lower(), "php" if path.endswith(".php") else "x")
        if key in self.cache:
            return self.cache[key]
        data = self.read(sha)
        lines = data.split(b"\n")
        if lines and lines[-1] == b"":
            lines.pop()
        raw = len(lines)
        nonblank = sum(1 for l in lines if l.strip())
        cases = 0
        text = data.decode("utf-8", errors="replace").splitlines()
        if path.endswith(".php"):
            for i, l in enumerate(text):
                m = PHP_FUNC_RE.search(l)
                if not m:
                    continue
                if m.group(1).lower().startswith("test") or any(
                        PHP_ATTR_RE.search(x) for x in text[max(0, i - 3):i]):
                    cases += 1
        else:
            cases = sum(1 for l in text if JS_TEST_RE.match(l))
        res = (raw, nonblank, cases)
        self.cache[key] = res
        return res

    def raw_json(self, sha):
        try:
            return json.loads(self.read(sha).decode("utf-8", errors="replace"))
        except Exception:
            return None


def measure(repo, sha, br, want_detail=False):
    tree = git(repo, "ls-tree", "-r", "-z", sha).split("\0")
    entries = {}
    for line in tree:
        if not line:
            continue
        meta, path = line.split("\t", 1)
        mode, typ, obj = meta.split()
        if typ == "blob":
            entries[path] = obj

    m = defaultdict(int)
    dirs = set()
    dir_detail = defaultdict(int)
    for path, obj in entries.items():
        c = classify(path)
        if c is None:
            continue
        area, is_test = c
        raw, nb, cases = br.stats(obj, path)
        m["files_" + area] += 1
        m["loc_" + area] += nb
        m["raw_" + area] += raw
        m["files_total"] += 1
        m["loc_total"] += nb
        m["raw_total"] += raw
        d = str(PurePosixPath(path).parent)
        dirs.add(d)
        dir_detail[d] += 1
        if is_test:
            m["test_files"] += 1
            m["test_loc"] += nb
            m["test_cases"] += cases
            if cases:
                m["test_files_with_cases"] += 1
        if area == "frontend" and path.startswith("src/pages/") and not is_test:
            m["fe_pages"] += 1
        if path.startswith("backend/app/Http/Controllers/") and not path.endswith("/Controller.php"):
            m["be_controllers"] += 1
        if path.startswith("backend/app/Models/"):
            m["be_models"] += 1

    # migrations
    for path in entries:
        if re.match(r"backend/database/migrations/[^/]+\.php$", path):
            m["migrations_laravel"] += 1
        elif re.match(r"supabase/migrations/[^/]+\.sql$", path):
            m["migrations_supabase"] += 1
        elif re.match(r"supabase/[^/]+\.sql$", path):
            m["schema_snapshot_files"] += 1
    m["migrations_total"] = m["migrations_laravel"] + m["migrations_supabase"]

    # dependencies (direct)
    def deps_npm(path):
        if path not in entries:
            return None
        j = br.raw_json(entries[path])
        if not isinstance(j, dict):
            return None
        return len(j.get("dependencies", {})), len(j.get("devDependencies", {}))

    r = deps_npm("package.json")
    m["dep_npm_runtime"], m["dep_npm_dev"] = r if r else (0, 0)
    b = deps_npm("backend/package.json")
    m["dep_backend_npm"] = (b[0] + b[1]) if b else 0
    comp_req = comp_dev = 0
    if "backend/composer.json" in entries:
        j = br.raw_json(entries["backend/composer.json"]) or {}
        flt = lambda d: [k for k in d if k != "php" and not k.startswith("ext-")]
        comp_req, comp_dev = len(flt(j.get("require", {}))), len(flt(j.get("require-dev", {})))
    m["dep_composer_runtime"], m["dep_composer_dev"] = comp_req, comp_dev
    m["dep_direct_total"] = (m["dep_npm_runtime"] + m["dep_npm_dev"] + m["dep_backend_npm"]
                             + comp_req + comp_dev)

    # lock-file (transitive) package counts
    lock = 0
    if "package-lock.json" in entries:
        j = br.raw_json(entries["package-lock.json"])
        if isinstance(j, dict):
            if "packages" in j:
                lock = len([k for k in j["packages"] if k])
            elif "dependencies" in j:
                lock = len(j["dependencies"])
    m["lock_npm_packages"] = lock
    clock = 0
    if "backend/composer.lock" in entries:
        j = br.raw_json(entries["backend/composer.lock"])
        if isinstance(j, dict):
            clock = len(j.get("packages", [])) + len(j.get("packages-dev", []))
    m["lock_composer_packages"] = clock

    m["modules"] = len(dirs)
    # frontend-only / backend-only module counts
    m["modules_frontend"] = len([d for d in dirs if d == "src" or d.startswith("src/")])
    m["modules_backend"] = len([d for d in dirs if d.startswith("backend") or d.startswith("supabase")])

    m["architecture"] = (
        "laravel+react" if any(p.startswith("backend/app/") for p in entries)
        else "supabase+react" if "supabase/schema.sql" in entries else "react-only")

    detail = None
    if want_detail:
        detail = {"modules": dict(sorted(dir_detail.items()))}
    return m, detail


def commit_meta(repo, sha):
    out = git(repo, "log", "-1", "--format=%H%x1f%aI%x1f%cI%x1f%an%x1f%s", sha).rstrip("\n")
    h, ad, cd, an, s = out.split("\x1f")
    return h, ad, cd, an, s


def churn(repo, sha):
    """Added/deleted lines and touched files restricted to counted SOURCE FILES."""
    parents = git(repo, "log", "-1", "--format=%P", sha).split()
    if parents:  # diff against the first parent (also for merge commits)
        out = git(repo, "diff-tree", "-r", "--numstat", "--no-renames", "-z", parents[0], sha)
    else:        # root commit
        out = git(repo, "diff-tree", "-r", "--root", "--numstat", "--no-renames", "-z", sha)
    add = dele = files = 0
    for rec in out.split("\0"):
        if not rec:
            continue
        parts = rec.split("\t", 2)
        if len(parts) < 3:
            continue
        a, d, path = parts
        if classify(path) is None or a == "-":
            continue
        add += int(a)
        dele += int(d)
        files += 1
    return add, dele, files


FIELDS = [
    "loc_total", "loc_frontend", "loc_backend_laravel", "loc_backend_supabase", "loc_other",
    "raw_total", "files_total", "files_frontend", "files_backend_laravel",
    "files_backend_supabase", "files_other", "modules", "modules_frontend", "modules_backend",
    "dep_direct_total", "dep_npm_runtime", "dep_npm_dev", "dep_backend_npm",
    "dep_composer_runtime", "dep_composer_dev", "lock_npm_packages", "lock_composer_packages",
    "migrations_total", "migrations_laravel", "migrations_supabase", "schema_snapshot_files",
    "test_files", "test_files_with_cases", "test_cases", "test_loc",
    "fe_pages", "be_controllers", "be_models", "architecture",
]


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--repo", default=".")
    ap.add_argument("--versions", help="TSV: label<TAB>sha")
    ap.add_argument("--series", help="ref whose full history (oldest first) is measured, e.g. 19bd7d3. Pin the last studied commit: a branch name such as main also includes commits added after the study")
    ap.add_argument("--first-parent", action="store_true",
                    help="with --series: follow only first parents (the mainline); side-branch "
                         "commits that were merged in are skipped, so the series is a single lineage")
    ap.add_argument("--out", required=True)
    ap.add_argument("--details", help="optional JSON with per-directory module detail (versions mode)")
    a = ap.parse_args()

    br = BlobReader(a.repo)
    rows, details = [], {}
    if a.versions:
        targets = []
        for line in open(a.versions, encoding="utf-8"):
            line = line.strip()
            if line and not line.startswith("#"):
                lab, sha = line.split("\t")[:2]
                targets.append((lab, sha))
    elif a.series:
        extra = ["--first-parent"] if a.first_parent else ["--topo-order"]
        shas = git(a.repo, "rev-list", "--reverse", *extra, a.series).split()
        targets = [("C%03d" % (i + 1), s) for i, s in enumerate(shas)]
    else:
        sys.exit("need --versions or --series")

    for lab, sha in targets:
        h, ad, cd, an, subj = commit_meta(a.repo, sha)
        m, det = measure(a.repo, h, br, want_detail=bool(a.details))
        add, dele, ft = churn(a.repo, h)
        row = {"label": lab, "sha": h[:7], "author_date": ad, "commit_date": cd,
               "author": an, "subject": subj,
               "src_lines_added": add, "src_lines_deleted": dele, "src_files_touched": ft}
        for f in FIELDS:
            row[f] = m.get(f, 0) if f != "architecture" else m["architecture"]
        rows.append(row)
        if det is not None:
            details[lab] = {"sha": h, **det}
        print("measured", lab, h[:7], file=sys.stderr)

    cols = ["label", "sha", "author_date", "commit_date", "author", "subject",
            "src_lines_added", "src_lines_deleted", "src_files_touched"] + FIELDS
    with open(a.out, "w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, fieldnames=cols)
        w.writeheader()
        w.writerows(rows)
    if a.details:
        with open(a.details, "w", encoding="utf-8") as fh:
            json.dump(details, fh, indent=1)


if __name__ == "__main__":
    main()
