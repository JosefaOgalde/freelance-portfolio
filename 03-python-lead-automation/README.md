# 03 · Python Lead Automation

A dependency-free Python pipeline that turns messy webhook leads into a clean, prioritized CRM-ready dataset and an executive summary — the kind of automation small and mid-sized businesses commission to stop copy-pasting form submissions.

## Business problem

Leads arrive from landing pages, ads and newsletters with inconsistent emails, phone formats, duplicate submissions and no indication of which ones deserve a call first. Sales teams lose hours cleaning data and miss the hot leads.

## What it does

1. **Ingest** – reads webhook JSON (a list, or `{"leads": [...]}`).
2. **Validate & normalize** – email format check and lower-casing, phone normalization (`+56 9 5555 0101` → `+56955550101`), budget parsing (`"$7,500"`, `"7.5k"`), UTM source/medium/campaign parsing from explicit fields or `page_url`.
3. **Deduplicate** – one record per normalized email; the most recent submission wins.
4. **Score** – budget (0–5 points) + timeline urgency (0–3 points) → `high` (≥ 7), `medium` (≥ 3), `low`.
5. **Export** – `leads_clean.csv` (CRM import ready) and `summary_report.md` (key numbers, source breakdown, prioritized follow-up list, rejected records with reasons, next actions).

### Scoring table

| Budget | Points | Timeline | Points |
| --- | ---: | --- | ---: |
| ≥ $10,000 | 5 | ASAP / ≤ 1 month | 3 |
| ≥ $5,000 | 3 | 2–3 months | 2 |
| ≥ $2,000 | 2 | Next quarter | 1 |
| ≥ $1,000 | 1 | Flexible / unspecified | 0 |

## Run it

Requires Python 3.9+. No packages needed.

```bash
cd 03-python-lead-automation
python3 lead_pipeline.py sample_leads.json --out-dir output
```

Expected output for the bundled sample:

```
Processed 6 records: 4 clean, 1 duplicate(s) removed, 1 rejected.
```

## Test it

```bash
python3 -m unittest -v        # standard library
# or, optionally
pip install -r requirements.txt && pytest
```

The suite (12 tests) covers validation, normalization, UTM parsing, deduplication, scoring, CSV export, report generation and the CLI.

## Files

| File | Purpose |
| --- | --- |
| `lead_pipeline.py` | Pipeline modules + CLI |
| `sample_leads.json` | Fictional dataset: 6 records incl. 1 duplicate and 1 invalid |
| `test_lead_pipeline.py` | Unit tests |
| `requirements.txt` | Optional `pytest` only |

All data is fictional demo data; every `.example` domain is reserved and non-routable.

## Extending for a client

Swap `export_csv` for a CRM API call (HubSpot, Pipedrive, Zoho), expose `process()` behind a Flask/FastAPI webhook endpoint, or post the Markdown summary to Slack on a schedule.
