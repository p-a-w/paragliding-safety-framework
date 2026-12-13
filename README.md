# Paragliding Safety Framework

Open contracts and analysis for paragliding safety (no acro). Not a tracking app.

**Status:** early public draft. The framework can hint at a possible emergency. It does not claim to detect or rule out accidents.

```text
[ Data ]  -- I1 -->  [ Analysis ]  -- I2 -->  [ Alarm ]
```

This repository owns **I1**, **I2**, and **Analysis**. Data sources and alarm channels stay with each platform.

Contracts, Stage 1/2 rules, and fixture expectations: [CONCEPT.md](CONCEPT.md).

## In this project

- **I1-SS** — one session, one time window of track points (plus optional I'm OK)
- **I2** — a judgement: level, indicators, uncertainty, action class
- **SS-Analysis** — file in, file out; no database
- Synthetic fixtures and expected I2 results

## Not in this project

- Tracking apps, live maps, race backends
- Databases, credentials, personal flight or user data
- How a platform maps its API onto I1 (Data adapter)
- How a platform sends mail, SMS, or dashboard alerts (Alarm adapter)

## Current slice

| Piece | Version |
|---|---|
| I1-SS | 1.2 |
| I2 fields | 0.1 |
| Analysis Stage 1, movement trace | `ss-stage1-v0.2` |
| Analysis Stage 2, judgement | `ss-v0.2` |

Not started here: I1-CS, IMU, nearby-pilot summaries, client analysis.

Default I1 window is **15 minutes**. Missing values are omitted, never written as `0`.

## Check

PHP 8.0 or newer.

```text
php analyze_i1_ss.php --self-test
```

Last line should be `self-test ok`.

## Licence

MIT. See [LICENSE](LICENSE).

## Contributing

Pull requests against `main`. Do not commit real tracks, names, or phone numbers. Use synthetic I1 only.
