#!/usr/bin/env python3
"""Lead ingestion pipeline: validate, normalize, deduplicate, score, export.

Standard library only. Typical use for SMB / CRM automation:

    python3 lead_pipeline.py sample_leads.json --out-dir output

Produces ``output/leads_clean.csv`` and ``output/summary_report.md`` and prints
a short run summary. Rejected records are listed in the report with reasons.
"""
from __future__ import annotations

import argparse
import csv
import json
import re
import sys
from collections import Counter
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Iterable
from urllib.parse import parse_qs, urlparse

EMAIL_RE = re.compile(r"^[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}$")
PRIORITY_ORDER = {"high": 0, "medium": 1, "low": 2}
CSV_FIELDS = [
    "name", "email", "phone", "company", "budget", "timeline",
    "source", "medium", "campaign", "score", "priority", "message",
]


@dataclass
class Lead:
    name: str
    email: str
    phone: str
    company: str
    budget: float
    timeline: str
    source: str
    medium: str
    campaign: str
    message: str
    score: int = 0
    priority: str = "low"

    def to_row(self) -> dict[str, Any]:
        return {f: getattr(self, f) for f in CSV_FIELDS}


@dataclass
class RejectedLead:
    index: int
    raw: dict[str, Any]
    reasons: list[str] = field(default_factory=list)


# --------------------------------------------------------------------------
# Normalization helpers
# --------------------------------------------------------------------------
def normalize_email(value: Any) -> str | None:
    """Return a lower-cased, trimmed email or None if the format is invalid."""
    if not isinstance(value, str):
        return None
    email = value.strip().lower()
    return email if EMAIL_RE.match(email) else None


def normalize_phone(value: Any) -> str | None:
    """Return phone in E.164-like form (+digits), or None when unusable.

    Numbers without a country code are kept as digits only, prefixed with '+'
    when they have 11-15 digits (assumed to include a country code).
    """
    if not isinstance(value, str):
        return None
    has_plus = value.strip().startswith("+")
    digits = re.sub(r"\D", "", value)
    if not 7 <= len(digits) <= 15:
        return None
    if has_plus or len(digits) >= 11:
        return f"+{digits}"
    return digits


def parse_budget(value: Any) -> float | None:
    """Parse numbers or strings like '$7,500' / '7.5k' into a float."""
    if isinstance(value, bool):
        return None
    if isinstance(value, (int, float)):
        return float(value) if value >= 0 else None
    if isinstance(value, str):
        text = value.strip().lower().replace(",", "").replace("$", "").replace("usd", "").strip()
        multiplier = 1.0
        if text.endswith("k"):
            multiplier, text = 1000.0, text[:-1]
        try:
            number = float(text) * multiplier
        except ValueError:
            return None
        return number if number >= 0 else None
    return None


def parse_utm(lead: dict[str, Any]) -> dict[str, str]:
    """Extract utm_source / utm_medium / utm_campaign.

    Explicit top-level ``utm_*`` keys win; otherwise they are parsed from
    ``page_url``. Missing values fall back to 'direct' / 'none' / ''.
    """
    params: dict[str, str] = {}
    url = lead.get("page_url")
    if isinstance(url, str) and url:
        query = parse_qs(urlparse(url).query)
        params = {k: v[0] for k, v in query.items() if v}
    source = str(lead.get("utm_source") or params.get("utm_source") or "direct").strip().lower()
    medium = str(lead.get("utm_medium") or params.get("utm_medium") or "none").strip().lower()
    campaign = str(lead.get("utm_campaign") or params.get("utm_campaign") or "").strip().lower()
    return {"source": source, "medium": medium, "campaign": campaign}


# --------------------------------------------------------------------------
# Validation
# --------------------------------------------------------------------------
def validate_lead(raw: Any) -> tuple[Lead | None, list[str]]:
    """Validate and normalize one raw record. Returns (lead, errors)."""
    if not isinstance(raw, dict):
        return None, ["record is not a JSON object"]

    errors: list[str] = []
    name = str(raw.get("name") or "").strip()
    if not name:
        errors.append("missing name")

    email = normalize_email(raw.get("email"))
    if email is None:
        errors.append("invalid email")

    phone = normalize_phone(raw.get("phone")) if raw.get("phone") else ""
    if raw.get("phone") and phone is None:
        errors.append("invalid phone")

    budget = parse_budget(raw.get("budget"))
    if budget is None:
        errors.append("invalid budget")

    if errors:
        return None, errors

    utm = parse_utm(raw)
    lead = Lead(
        name=name,
        email=email or "",
        phone=phone or "",
        company=str(raw.get("company") or "").strip(),
        budget=budget or 0.0,
        timeline=str(raw.get("timeline") or "").strip().lower(),
        message=" ".join(str(raw.get("message") or "").split()),
        **utm,
    )
    return lead, []


# --------------------------------------------------------------------------
# Deduplication & scoring
# --------------------------------------------------------------------------
def deduplicate(leads: Iterable[Lead]) -> tuple[list[Lead], int]:
    """Keep one lead per normalized email; the latest submission wins.

    Order of first appearance is preserved. Returns (unique_leads, n_removed).
    """
    unique: dict[str, Lead] = {}
    removed = 0
    for lead in leads:
        if lead.email in unique:
            removed += 1
        unique[lead.email] = lead  # later record replaces earlier one
    return list(unique.values()), removed


def timeline_points(timeline: str) -> int:
    """3 = urgent (<= 1 month), 2 = near term (2-3 months), 1 = next quarter, 0 = unspecified."""
    text = timeline.lower()
    if any(k in text for k in ("asap", "urgent", "immediately", "this week", "1 month", "one month")):
        return 3
    if any(k in text for k in ("2-3 month", "2 month", "3 month", "next month")):
        return 2
    if "quarter" in text:
        return 1
    return 0


def budget_points(budget: float) -> int:
    if budget >= 10000:
        return 5
    if budget >= 5000:
        return 3
    if budget >= 2000:
        return 2
    if budget >= 1000:
        return 1
    return 0


def score_lead(lead: Lead) -> Lead:
    """Score = budget points (0-5) + timeline points (0-3).

    >= 7 -> high, >= 3 -> medium, otherwise low.
    """
    lead.score = budget_points(lead.budget) + timeline_points(lead.timeline)
    if lead.score >= 7:
        lead.priority = "high"
    elif lead.score >= 3:
        lead.priority = "medium"
    else:
        lead.priority = "low"
    return lead


# --------------------------------------------------------------------------
# Pipeline, export and reporting
# --------------------------------------------------------------------------
def process(records: Iterable[Any]) -> dict[str, Any]:
    valid: list[Lead] = []
    rejected: list[RejectedLead] = []
    total = 0
    for index, raw in enumerate(records):
        total += 1
        lead, errors = validate_lead(raw)
        if lead is None:
            rejected.append(RejectedLead(index, raw if isinstance(raw, dict) else {"value": raw}, errors))
        else:
            valid.append(lead)

    unique, removed = deduplicate(valid)
    for lead in unique:
        score_lead(lead)
    unique.sort(key=lambda l: (PRIORITY_ORDER[l.priority], -l.score, -l.budget, l.name))
    return {"total": total, "leads": unique, "duplicates_removed": removed, "rejected": rejected}


def export_csv(leads: Iterable[Lead], path: Path) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("w", newline="", encoding="utf-8") as handle:
        writer = csv.DictWriter(handle, fieldnames=CSV_FIELDS)
        writer.writeheader()
        for lead in leads:
            writer.writerow(lead.to_row())


def generate_report(result: dict[str, Any], generated_at: datetime | None = None) -> str:
    leads: list[Lead] = result["leads"]
    rejected: list[RejectedLead] = result["rejected"]
    stamp = (generated_at or datetime.now(timezone.utc)).strftime("%Y-%m-%d %H:%M UTC")
    by_priority = Counter(l.priority for l in leads)
    by_source = Counter(l.source for l in leads)
    pipeline_value = sum(l.budget for l in leads)
    high_value = sum(l.budget for l in leads if l.priority == "high")

    lines = [
        "# Lead Pipeline - Executive Summary",
        "",
        f"_Generated: {stamp}_",
        "",
        "## Key numbers",
        "",
        "| Metric | Value |",
        "| --- | ---: |",
        f"| Records received | {result['total']} |",
        f"| Rejected (invalid) | {len(rejected)} |",
        f"| Duplicates removed | {result['duplicates_removed']} |",
        f"| Clean, unique leads | {len(leads)} |",
        f"| High / Medium / Low | {by_priority['high']} / {by_priority['medium']} / {by_priority['low']} |",
        f"| Total pipeline value | ${pipeline_value:,.0f} |",
        f"| High-priority value | ${high_value:,.0f} |",
        "",
        "## Leads by acquisition source",
        "",
    ]
    if by_source:
        lines += ["| Source | Leads |", "| --- | ---: |"]
        lines += [f"| {s} | {n} |" for s, n in by_source.most_common()]
    else:
        lines.append("No valid leads.")

    lines += ["", "## Prioritized follow-up list", ""]
    if leads:
        lines += ["| Priority | Lead | Company | Budget | Timeline | Score |", "| --- | --- | --- | ---: | --- | ---: |"]
        for l in leads:
            lines.append(
                f"| {l.priority.upper()} | {l.name} ({l.email}) | {l.company or '-'} | ${l.budget:,.0f} | {l.timeline or '-'} | {l.score} |"
            )
    else:
        lines.append("No leads to follow up.")

    lines += ["", "## Rejected records", ""]
    if rejected:
        for r in rejected:
            label = r.raw.get("email") or r.raw.get("name") or f"record #{r.index}"
            lines.append(f"- Record #{r.index} ({label}): {', '.join(r.reasons)}")
    else:
        lines.append("None - all records passed validation.")

    lines += [
        "",
        "## Recommended next actions",
        "",
        f"1. Contact the {by_priority['high']} high-priority lead(s) within 24 hours.",
        f"2. Send a tailored proposal to the {by_priority['medium']} medium-priority lead(s) this week.",
        f"3. Add the {by_priority['low']} low-priority lead(s) to a nurture sequence.",
        "",
    ]
    return "\n".join(lines)


def load_records(path: Path) -> list[Any]:
    with path.open(encoding="utf-8") as handle:
        data = json.load(handle)
    if isinstance(data, dict):
        data = data.get("leads", [data])
    if not isinstance(data, list):
        raise ValueError("input JSON must be a list of leads or an object with a 'leads' list")
    return data


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Validate, deduplicate, score and report on webhook leads.")
    parser.add_argument("input", type=Path, help="Path to a JSON file with lead records")
    parser.add_argument("--out-dir", type=Path, default=Path("output"), help="Output directory (default: ./output)")
    args = parser.parse_args(argv)

    try:
        records = load_records(args.input)
    except (OSError, ValueError) as exc:
        print(f"error: {exc}", file=sys.stderr)
        return 1

    result = process(records)
    csv_path = args.out_dir / "leads_clean.csv"
    report_path = args.out_dir / "summary_report.md"
    export_csv(result["leads"], csv_path)
    report_path.write_text(generate_report(result), encoding="utf-8")

    print(
        f"Processed {result['total']} records: {len(result['leads'])} clean, "
        f"{result['duplicates_removed']} duplicate(s) removed, {len(result['rejected'])} rejected."
    )
    print(f"CSV:    {csv_path}\nReport: {report_path}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
