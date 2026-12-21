import json
import unittest
from qa_ci import normalize


class Reports(unittest.TestCase):
    def test_playwright_nested_retries(self):
        results = [{"status": "timedOut", "error": "secret"}, {"status": "passed", "duration": 67}]
        spec = {"title": "[TC-17] Sign in", "tests": [{"results": results}]}
        report = {"suites": [{"suites": [{"specs": [spec]}]}]}
        data = normalize(json.dumps(report).encode())
        self.assertEqual(17, data[0]["case_id"])
        self.assertEqual(["failed", "passed"], [a["outcome"] for a in data[0]["attempts"]])
        self.assertNotIn("secret", str(data))

    def test_junit(self):
        data = normalize(b'<testsuite><testcase name="other"/><testcase name="[TC-4]" time="0.2"><failure/></testcase></testsuite>')
        self.assertEqual(200, data[0]["attempts"][0]["duration_ms"])
        self.assertEqual("failed", data[0]["attempts"][0]["outcome"])

    def test_ambiguous_reports(self):
        for xml in [b'<testsuite/>', b'<testsuite><testcase name="[TC-4]"/><testcase name="[TC-4]"/></testsuite>']:
            with self.assertRaises(ValueError):
                normalize(xml)
