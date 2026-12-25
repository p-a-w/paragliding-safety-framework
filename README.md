# Paragliding Safety Framework

**An open-source, platform-independent analysis component for paragliding safety.**

The Paragliding Safety Framework (PGSF) analyses recent flight-tracking data and looks for movement patterns that may indicate a possible emergency. It returns a structured assessment that a tracking platform can use in its own safety workflow.

PGSF is **not a tracking app**. It does not confirm or rule out an accident; it provides an additional signal for human review.

> **Project status:** early public development. The current implementation focuses on non-acro paragliding. It has not been certified as a safety system and must not be used as the sole basis for rescue or emergency decisions.

## Why this project exists

When a pilot has an accident, it may take time before someone notices that something is wrong. The pilot may be unable to make an emergency call, and other people may not have seen the incident.

Flight-tracking data is often already being collected. Changes in movement may provide useful additional information — for example, strong sink followed by stillness or a loss of track updates.

Such a pattern does not prove that an accident has happened. A normal landing, packing up, a temporary loss of signal or a failed app can produce similar data. PGSF therefore does not make an automatic rescue decision. It identifies situations that may deserve a closer look.

## Already in practical use

The current server-side analysis is integrated into [Hike n Fly Live Tracking](https://hike-n-fly.ch/). It provides an additional layer of safety monitoring for races and training sessions that use the platform's live tracking.

When pilots are already sending their position through the platform, no separate tracking app or additional pilot action is needed for this analysis. The platform uses the result in its own Safety Dashboard and decides how it should be handled.

This is one practical use of the framework. The aim is to make the analysis reusable by other tracking platforms and projects as well.

## How it works

```text
[Tracking data]
      │
      ▼
[Platform data adapter] -- I1-SS --> [PGSF analysis] -- I2 --> [Platform safety workflow]
                                                                    │
                                                                    ▼
                                                          review / alert / action
```

1. **Data:** A tracking platform collects position updates. Its adapter prepares the relevant data in the PGSF input format, **I1**.
2. **Analysis:** PGSF analyses one pilot's recent movement history and produces a structured result, **I2**.
3. **Platform workflow:** The platform decides what to do — for example, show the result on a dashboard, ask someone to check the situation, or trigger an alert under its own procedures.

The separation is intentional. PGSF does not need to know where the track data comes from, and it does not send emails, SMS messages or other alerts. A platform can integrate the analysis without replacing its existing tracking, mapping or notification system.

## What the current analysis looks for

The current implementation uses a default observation window of **5 minutes**. It identifies movement phases such as flying, strong sink, walking or running, stillness, and missing track data. It then assesses how those phases relate to one another. For example, strong sink followed by stillness or a prolonged loss of track updates is more concerning than a normal pause after walking.

The result includes a level, indicators describing the observed situation, an uncertainty value and an action class (`none`, `review` or `escalate`). The action class is guidance for the integrating platform; it does not trigger an alert by itself.

| Level | Meaning in the current implementation |
|---|---|
| `normal` | No inactive phase requiring review was identified; this can include continued movement or walking. |
| `watch` | The track became inactive after flight, or there is no clear recent movement. This needs context and may simply be a landing, packing, loss of signal or app failure. |
| `critical_suspect` | Strong sink was followed by stillness or missing track data. This is a more concerning pattern that may call for escalation under the platform's own procedures. |
| `warning` | Defined in the output contract, but not assigned by the current analysis version. |

These levels are **indications, not diagnoses**. `watch` does not mean that an accident has happened, and `critical_suspect` is not proof of an accident. The uncertainty and indicators help the platform make a proportionate decision.

## What this repository contains

This repository contains:

- **I1-SS** and **I1-CS** — the input contracts for server-side and client-side analysis;
- **I2** — the output contract, including level, indicators, uncertainty and action class;
- **SS Analysis** — a stateless PHP command-line tool that reads I1-SS and writes I2;
- **CS Analysis** — a stateless PHP command-line tool that reads I1-CS and writes I2;
- **Synthetic fixtures** — sample inputs and expected results used by the self-test (SS: `i1_ss_fixtures/`, CS: `i1_cs_fixtures/`)

An **example data adapter for IGC files** lives in `utilities/igc_to_pgsf_i1_cs_dump_batch.php`. It is a reference for platform adapters, not part of the core analysis contract. See [Try your own IGC file](#try-your-own-igc-file-example-adapter) below.

The analysis is deliberately stateless: it reads input and produces output. It does not need a database or a connection to a tracking platform.

The repository does **not** contain tracking apps, live maps, race backends, platform databases, platform-specific data or alarm adapters, personal flight data, or rescue procedures. Those parts remain the responsibility of the platform or organisation integrating PGSF.

## Current status and limitations

| Component | Current version / status |
|---|---|
| Input contract (SS) | I1-SS 2.0 + 2.1 |
| Input contract (CS) | I1-CS 2.0 |
| Output contract | I2 0.1 |
| Stage 1 — movement trace (SS) | `ss-stage1-v0.3` |
| Stage 2 — judgement (SS) | `ss-v0.3` |
| Stage 2 — judgement (CS) | `cs-v0.1` |
| Execution | Stateless PHP CLI (SS and CS) |

The default observation window is 5 minutes, but its length is supplied in the input package and is not hard-coded in the analysis.

The current implementation does not determine height above ground, interpret terrain or local context, or use data from nearby pilots. Acro flight is outside the current scope. IMU data and a complete personal emergency-contact service remain future topics.

For the exact input and output fields, analysis rules, limitations and test cases, see [CONCEPT.md](CONCEPT.md).

## Try the self-test

Requirements: **PHP 8.0 or newer**.

```bash
git clone https://github.com/p-a-w/paragliding-safety-framework.git
cd paragliding-safety-framework
php analyze_i1_ss.php --self-test
php analyze_i1_cs.php --self-test
```

The final line should be `self-test ok`. To inspect the command-line options, run `php analyze_i1_ss.php --help` or `php analyze_i1_cs.php --help`. The analysers accept I1-SS / I1-CS JSON input and write I2 JSON results; see [CONCEPT.md](CONCEPT.md) and the synthetic fixtures for examples.

## Try your own IGC file (example adapter)

If you have a `.igc` flight log and want to see how the **client-side (CS)** analysis would judge overlapping 5-minute windows along the track, use the example utility in `utilities/`. It does **not** upload data anywhere; everything runs locally.

**Requirements:** PHP 8.0 or newer, a clone of this repository, and your own `.igc` file (keep personal tracks off GitHub — see [Incident tracks and test data](#incident-tracks-and-test-data)).

**1. Verify the utility**

```bash
php utilities/igc_to_pgsf_i1_cs_dump_batch.php --self-test
```

Expect `self-test ok` on STDERR (no tabular output).

**2. Analyse one flight**

From the repository root:

```bash
php utilities/igc_to_pgsf_i1_cs_dump_batch.php --igc=/absolute/or/relative/path/to/flight.igc
```

Optional:

- `--log=/path/to/output.log` — same lines as STDOUT; if omitted, a log file `i1_cs_batch_<session>.log` is created next to the `.igc` file.
- `--session=my_label` — opaque `session_id` in the synthetic I1 packages (default: filename without `.igc`).

**3. Read the output**

Each window is one tab-separated line:

| Column (in order) | Meaning |
|---|---|
| `end_unix` | Right edge of the 5-minute window (Unix seconds, UTC). |
| `level` | I2 level for that window (`normal`, `watch`, `critical_suspect`, …). |
| `uncertainty` | I2 uncertainty (`low`, `medium`, `high`). |
| `indicators` | Comma-separated I2 indicators. |
| `modifiers` | Comma-separated modifiers, or `-` if none. |
| (last field) | Stage-1 movement segments (`movement: flying 120s \| …`) for debugging. |

After the lines, a short **pivot** summarizes how many windows fell into each level and uncertainty bucket.

**What this is for:** exploring patterns on a recorded track and understanding how an I1-CS adapter could feed `analyze_i1_cs.php`. **What it is not:** a certified safety check, a live-tracking integration, or proof that an accident did or did not occur. For field-level contracts and analysis rules, use [CONCEPT.md](CONCEPT.md).

Command-line details also appear in `php utilities/igc_to_pgsf_i1_cs_dump_batch.php --help`. [CONCEPT.md](CONCEPT.md) intentionally does not document platform-specific adapters.

## How you can contribute

The project needs more than code. Feedback from pilots, safety specialists, race organisers and tracking-platform developers is just as useful.

You can help by reviewing the concept, identifying missing scenarios or possible false alarms, suggesting synthetic test cases, improving the analysis or documentation, or exploring an integration with another tracking platform.

**A small first contribution is enough:** read [CONCEPT.md](CONCEPT.md) and open a GitHub issue with one question, one weakness or one scenario you think the framework should address. You do not need to be a developer to take part.

### Incident tracks and test data

Real incident and near-miss tracks can be valuable for validation. If you can help with suitable IGC files, open a GitHub issue asking for a private contact channel. The maintainer can then agree a safe and appropriate way to share and anonymise the data.

**Do not upload real flight tracks, personal data, names or phone numbers to this repository or to public issues.** The repository uses synthetic test data only. Do not share another pilot's track without their permission.

### Code contributions

Pull requests against `main` are welcome. Please use synthetic I1 data in tests and keep real-world personal data out of the repository. For questions or proposals, open a GitHub issue without attaching private tracks or personal information.

## Licence

The project is released under the [MIT Licence](LICENSE).

---

**A practical starting point:** read this page for the purpose and current scope, then see [CONCEPT.md](CONCEPT.md) for the technical contracts and the precise behaviour of the current implementation.
