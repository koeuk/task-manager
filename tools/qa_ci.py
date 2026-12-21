#!/usr/bin/env python3
"""Normalize Playwright JSON or JUnit XML and submit a complete QA plan."""
import argparse
import json
import os
import re
import sys
from pathlib import Path
from urllib import error, parse, request
from xml.etree import ElementTree

CASE = re.compile(r'\[TC-([1-9][0-9]*)\]')


def case_id(name):
    matches = CASE.findall(name)
    if len(matches) > 1:
        raise ValueError("Give each test only one [TC-number] tag")
    return int(matches[0]) if matches else None


def attempt(outcome, duration):
    # Report summaries only. Raw errors, captured output and traces can contain secrets.
    result = {"outcome": outcome}
    if duration is not None:
        result["duration_ms"] = round(float(duration))
    if outcome != "passed":
        result["message"] = f"Runner reported {outcome}. See the original CI report."
    return result


def playwright(report):
    def visit(suite):
        for spec in suite.get("specs", []):
            number = case_id(spec["title"])
            if not number:
                continue
            for test in spec["tests"]:
                states = {"passed": "passed", "skipped": "skipped", "failed": "failed",
                          "timedOut": "failed", "interrupted": "blocked"}
                yield number, [attempt(states[r["status"]], r.get("duration")) for r in test["results"]]
        for child in suite.get("suites", []):
            yield from visit(child)
    if report.get("errors"):
        raise ValueError("Playwright reported global errors. Resolve them before importing")
    yield from visit(report)


def junit(data):
    if b'<!DOCTYPE' in data.upper() or b'<!ENTITY' in data.upper():
        raise ValueError("Unsupported XML declarations")
    for test in ElementTree.fromstring(data).iter('testcase'):
        number = case_id(test.attrib["name"])
        if not number:
            continue
        retries = [attempt("failed", None) for child in test
                   if child.tag in ("flakyFailure", "flakyError", "rerunFailure", "rerunError")]
        tags = {child.tag for child in test}
        state = "failed" if tags & {"error", "failure"} else "skipped" if "skipped" in tags else "passed"
        duration = float(test.attrib["time"]) * 1000 if test.get("time") else None
        yield number, retries + [attempt(state, duration)]


def normalize(data):
    rows = junit(data) if data.lstrip().startswith(b'<') else playwright(json.loads(data))
    result = {}
    for number, attempts in rows:
        if number in result:
            raise ValueError(f"Duplicate TC-{number}. Submit one browser/environment per connection")
        if not attempts:
            raise ValueError(f"No recorded attempt for TC-{number}")
        result[number] = {"case_id": number, "attempts": attempts}
    if not result:
        raise ValueError("No [TC-number] tests found")
    return [result[key] for key in sorted(result)]


class NoRedirect(request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def api(path, payload=None):
    base = os.environ["QA_API_URL"].rstrip('/')
    url = parse.urlsplit(base)
    if url.scheme != 'https' and not (url.scheme == 'http' and url.hostname in ('localhost', '127.0.0.1', '::1')):
        raise ValueError("Use an HTTPS API URL or localhost")
    token = os.environ["QA_CI_TOKEN"]
    headers = {"Authorization": "Bearer " + token, "Accept": "application/json", "Content-Type": "application/json"}
    body = json.dumps(payload).encode() if payload else None
    req = request.Request(base + '/qa/ci/' + path, data=body, headers=headers)
    with request.build_opener(NoRedirect()).open(req, timeout=60) as response:
        return json.load(response)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("report", nargs="?", type=Path)
    parser.add_argument("--poll", action="store_true", help="Print pending job ID or an empty line")
    parser.add_argument("--job", help="Complete the pending job, using its ID for deduplication")
    parser.add_argument("--external-id", help="Unique CI run ID for an unscheduled report")
    parser.add_argument("--build")
    parser.add_argument("--release", type=int)
    parser.add_argument("--candidate", type=int)
    parser.add_argument("--dry-run", action="store_true", help="Print JSON without contacting the server")
    args = parser.parse_args()
    if args.poll:
        if args.dry_run:
            parser.error("--poll requires network access")
        print(api('job')['job_id'] or '')
        return
    if not args.report or not args.build or bool(args.job) == bool(args.external_id):
        parser.error("Provide report, --build and either --job or --external-id")
    if (args.release is None) != (args.candidate is None):
        parser.error("Supply --release and --candidate together")
    payload = {"build": args.build, "external_id": args.job or args.external_id,
               "results": normalize(args.report.read_bytes())}
    if args.job:
        payload["job_id"] = args.job
    if args.release is not None:
        payload.update(release_id=args.release, candidate_revision=args.candidate)
    print(json.dumps(payload if args.dry_run else api('results', payload)))


if __name__ == "__main__":
    try:
        main()
    except error.HTTPError as exc:
        sys.exit(f"QA import rejected (HTTP {exc.code}). Check connection, plan cases and candidate.")
    except (ValueError, KeyError, TypeError, OSError, ElementTree.ParseError) as exc:
        sys.exit(f"QA runner error: {exc}")
