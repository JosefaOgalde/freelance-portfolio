"""Unit tests for lead_pipeline. Run: python3 -m unittest -v"""
import csv
import json
import tempfile
import unittest
from datetime import datetime, timezone
from pathlib import Path

import lead_pipeline as lp

SAMPLE = Path(__file__).with_name("sample_leads.json")


def make_lead(**overrides):
    base = dict(name="A", email="a@x.example", phone="", company="", budget=0.0,
                timeline="", source="direct", medium="none", campaign="", message="")
    base.update(overrides)
    return lp.Lead(**base)


class ValidationTests(unittest.TestCase):
    def test_email_normalization(self):
        self.assertEqual(lp.normalize_email("  Foo.Bar@Example.COM "), "foo.bar@example.com")
        self.assertIsNone(lp.normalize_email("not-an-email"))
        self.assertIsNone(lp.normalize_email("a@b"))
        self.assertIsNone(lp.normalize_email(None))

    def test_phone_normalization(self):
        self.assertEqual(lp.normalize_phone("+56 9 5555 0101"), "+56955550101")
        self.assertEqual(lp.normalize_phone("56955550101"), "+56955550101")
        self.assertEqual(lp.normalize_phone("(415) 555-0132"), "4155550132")
        self.assertIsNone(lp.normalize_phone("123"))

    def test_budget_parsing(self):
        self.assertEqual(lp.parse_budget(5000), 5000.0)
        self.assertEqual(lp.parse_budget("$7,500"), 7500.0)
        self.assertEqual(lp.parse_budget("7.5k"), 7500.0)
        self.assertIsNone(lp.parse_budget("lots"))
        self.assertIsNone(lp.parse_budget(-5))
        self.assertIsNone(lp.parse_budget(True))

    def test_utm_from_url_and_explicit_override(self):
        utm = lp.parse_utm({"page_url": "https://x.example/?utm_source=Google&utm_medium=cpc&utm_campaign=Spring"})
        self.assertEqual(utm, {"source": "google", "medium": "cpc", "campaign": "spring"})
        self.assertEqual(lp.parse_utm({"utm_source": "newsletter"})["source"], "newsletter")
        self.assertEqual(lp.parse_utm({})["source"], "direct")

    def test_validate_lead_ok_and_errors(self):
        lead, errors = lp.validate_lead({"name": "Ana", "email": "ANA@x.example", "budget": "2k"})
        self.assertEqual(errors, [])
        self.assertEqual((lead.email, lead.budget), ("ana@x.example", 2000.0))
        lead, errors = lp.validate_lead({"name": "", "email": "bad", "budget": "x", "phone": "1"})
        self.assertIsNone(lead)
        self.assertEqual(set(errors), {"missing name", "invalid email", "invalid phone", "invalid budget"})
        self.assertEqual(lp.validate_lead("oops")[1], ["record is not a JSON object"])


class DedupeAndScoringTests(unittest.TestCase):
    def test_deduplicate_keeps_latest(self):
        first = make_lead(name="Old", email="a@x.example", budget=1.0)
        other = make_lead(name="Other", email="b@x.example")
        latest = make_lead(name="New", email="a@x.example", budget=2.0)
        unique, removed = lp.deduplicate([first, other, latest])
        self.assertEqual(removed, 1)
        self.assertEqual([l.name for l in unique], ["New", "Other"])

    def test_scoring_priorities(self):
        high = lp.score_lead(make_lead(budget=12000, timeline="asap"))
        medium = lp.score_lead(make_lead(budget=4500, timeline="2-3 months"))
        low = lp.score_lead(make_lead(budget=500, timeline="flexible"))
        self.assertEqual((high.priority, high.score), ("high", 8))
        self.assertEqual(medium.priority, "medium")
        self.assertEqual((low.priority, low.score), ("low", 0))


class EndToEndTests(unittest.TestCase):
    def setUp(self):
        self.result = lp.process(lp.load_records(SAMPLE))

    def test_sample_dataset_counts(self):
        self.assertEqual(self.result["total"], 6)
        self.assertEqual(len(self.result["rejected"]), 1)
        self.assertEqual(self.result["duplicates_removed"], 1)
        self.assertEqual(len(self.result["leads"]), 4)

    def test_sorted_by_priority_and_duplicate_resolved(self):
        leads = self.result["leads"]
        self.assertEqual(leads[0].email, "camila.reyes@northwind-demo.example")
        self.assertEqual(leads[0].priority, "high")
        self.assertEqual(leads[0].budget, 15000.0)  # latest submission wins
        self.assertEqual(leads[0].source, "newsletter")
        order = [lp.PRIORITY_ORDER[l.priority] for l in leads]
        self.assertEqual(order, sorted(order))

    def test_csv_export(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "out" / "leads.csv"
            lp.export_csv(self.result["leads"], path)
            with path.open(newline="", encoding="utf-8") as handle:
                rows = list(csv.DictReader(handle))
        self.assertEqual(len(rows), 4)
        self.assertEqual(list(rows[0].keys()), lp.CSV_FIELDS)

    def test_report_generation(self):
        report = lp.generate_report(self.result, datetime(2026, 1, 1, tzinfo=timezone.utc))
        self.assertIn("# Lead Pipeline - Executive Summary", report)
        self.assertIn("| Records received | 6 |", report)
        self.assertIn("| Duplicates removed | 1 |", report)
        self.assertIn("Rejected records", report)
        self.assertIn("not-an-email", report)
        self.assertIn("2026-01-01 00:00 UTC", report)

    def test_cli_main(self):
        with tempfile.TemporaryDirectory() as tmp:
            self.assertEqual(lp.main([str(SAMPLE), "--out-dir", tmp]), 0)
            self.assertTrue((Path(tmp) / "leads_clean.csv").exists())
            self.assertTrue((Path(tmp) / "summary_report.md").exists())
            bad = Path(tmp) / "bad.json"
            bad.write_text(json.dumps("nope"))
            self.assertEqual(lp.main([str(bad), "--out-dir", tmp]), 1)


if __name__ == "__main__":
    unittest.main()
