# Paragliding Safety Framework

Public concept for the current slice. Early draft, not a finished safety system.

The framework can hint at a possible emergency. It does not claim to detect or rule out accidents.

This file is the open contract: pipeline, I1-SS, I2, and the synthetic fixtures. One later section reports a real-world replay. That report is not part of the contract. It is not a tracking product, and it does not describe any platform's database or alarm channels.

## Pipeline

```text
[ Data ]  -- I1 -->  [ Analysis ]  -- I2 -->  [ Alarm ]
```

| Module | Does | Must not |
|---|---|---|
| Data | Collect raw input, do a coarse check, hand over I1 | Judge, or raise an alarm |
| Analysis | Read I1 and emit I2. Two stages, same process: Stage 1 labels movement, Stage 2 writes the judgement | Know the data source, send mail or SMS, draw a dashboard |
| Alarm | Act on I2 through its own channels | Re-interpret the track |

I1 and I2 are contracts (fields, units, versions, missing-value rules). They are not a transport. A function call, a file, a queue, or HTTP are all valid, as long as the JSON is the same.

Analysis is one module, not two products. Stage 1 and Stage 2 are its internal steps. Data hands over I1. Alarm receives I2. Neither sees the stages.

Server-side (SS) and client-side (CS) pipelines share the same idea. They are not clones. CS sees denser device data. SS sees a thinned, delayed track window. The same event may be `watch` on the server and something else on a device. That is expected.

## What belongs in I1

I1 is evidence about the pilot's current state, not a rescue dossier.

| In I1                               | Not in I1 or I2                                 |
| ----------------------------------- | ----------------------------------------------- |
| Track, speed, altitude              | Names, phone numbers, ICE contacts              |
| Last self-report (`imok`) - only SS | Map or live-tracking URLs, SMS text, recipients |
|                                     | Who to call, alarm channels, medical history    |

Test: would another platform need the same value to form the same health judgement? If yes, it belongs in I1. If it is only needed to notify someone, it belongs in Alarm.

A self-report is data, like GPS. This slice encodes a positive I'm-OK as the presence of `imok.t`. Analysis Stage 2 applies it and may only downgrade. Alarm must not re-interpret the track by combining a GPS-only I2 with a side-channel check-in. Alarm may still act immediately on a local tap (latency) and may debounce a local prompt without writing that tap into I1-CS. The server window still needs the last statement in I1-SS.

Identity stays out. `session_id` is opaque. I2 is the judgement, not a contact sheet. Last position is already in `points`.

## What this repository owns

- I1-SS 2.0+2.1 and I1-CS 2.0
- I2 fields 0.1
- Analysis contracts and logic for both server-side (SS) and client-side (CS) pipelines
- Synthetic fixtures for both pipelines

Not here: tracking apps, live maps, race backends, databases, credentials, personal flight or user data, data adapters, or alarm adapters.

The repository contains contracts, analysis logic, and a reference implementation for both the server-side (PHP CLI) and client-side pipelines.

## Rules that apply to both contracts

- Unknown fields are ignored.
- A missing value is omitted. Never write it as `0`.
- Versioning follows semantic rules: backward-compatible additions (new optional fields) increase the minor version; breaking changes increase the major version. The current contracts are at major version 2.0.
- No real names, phone numbers, or other people's tracks.
- `session_id` is an opaque string. Analysis does not interpret it.
- One package is one session and one window. Input may be one JSON object or an array of objects. Output is always an array of I2 objects, same order.
- Invalid I1 produces no I2. The CLI exits with an error.

Default window length is **5 minutes** (`duration_s` 300). Analysis reads the length from the package. It does not hard-code it.

Times are absolute Unix seconds. Not deltas from `end_unix`.

## Server-side pipeline (SS)

## I1-SS

`i1_version` is `"2.0"` or `"2.1"`. Version 2.0 removes the unused required field `last_fix_before_window` from 1.2; feeders must not send it (unknown fields are ignored). Version 2.1 adds optional `imok.ok` (JSON boolean; omit means OK). `speed_kmh` and `imok` are optional. Omit them when unknown.

| Field | Required | Meaning |
|---|---|---|
| `i1_version` | yes | `"2.0"` or `"2.1"` |
| `pipeline` | yes | `"ss"` |
| `session_id` | yes | Opaque string |
| `window.end_unix` | yes | Right edge of the window, Unix seconds |
| `window.duration_s` | yes | Window length in seconds |
| `points` | yes | Ascending list, only inside `[end_unix − duration_s, end_unix]` |
| `points[].t` | yes | Unix seconds, absolute |
| `points[].lat`, `points[].lng` | yes | WGS84 decimal degrees |
| `points[].alt_m` | no | Metres. Omit if unknown |
| `points[].speed_kmh` | no | Ground speed, km/h. Omit if unknown |
| `imok` | no | Last known I'm OK for this session. Omit the key if there is none |
| `imok.t` | yes, if `imok` is present | Unix seconds, absolute. May be before the window |
| `imok.ok` | no | JSON boolean `true` or `false`. Omit or `true`: OK (Stage 2 may downgrade). `false`: not OK (Stage 2 always escalates). Must be a JSON boolean, not `0`/`1` |

I'm OK is data, not an alarm override. Data passes the last known statement and does not drop it for being old. Analysis Stage 1 does not read it. Analysis Stage 2 may only downgrade when `imok.ok` is omitted or `true`. `imok.ok` `false` always escalates. No statement is not evidence of an accident. One object, not a list. No location on the tap. Presence of `imok` without `ok` means OK. See [What belongs in I1](#what-belongs-in-i1).

Not in this slice: course, horizontal accuracy, height above ground, nearby pilots, IMU, names, phone numbers, or alarm-channel fields. Do not send those as empty keys.

```json
{
  "i1_version": "2.0",
  "pipeline": "ss",
  "session_id": "example",
  "window": { "end_unix": 1710000600, "duration_s": 300 },
  "points": [
    { "t": 1710000000, "lat": 46.82101, "lng": 8.40212, "speed_kmh": 28 }
  ]
}
```

With I'm OK. Without a statement, omit `imok`:

```json
{
  "i1_version": "2.0",
  "pipeline": "ss",
  "session_id": "example",
  "window": { "end_unix": 1710000600, "duration_s": 300 },
  "points": [
    { "t": 1710000000, "lat": 46.82101, "lng": 8.40212, "speed_kmh": 28 }
  ],
  "imok": { "t": 1710000500 }
}
```

## Analysis — Stage 1 — movement trace

Stage 1 is the first step inside Analysis. It does not set `level`. It labels the window. One label at a time, channel `movement`.

| Label | Meaning |
|---|---|
| `flight` | Ordinary flight |
| `sink_strong` | Strong sink |
| `walk` | Walking or running |
| `still` | Not moving |
| `gap` | No points |

Priority, so sink is not swallowed by flight: `gap`, then `sink_strong`, then speed (`flight` / `walk` / `still`).

Frozen thresholds for this slice (`ss-stage1-v0.2`):

| Constant | Value | Effect |
|---|---|---|
| Flight speed | `>= 13` km/h | `flight` |
| Walk speed | `>= 2` km/h | `walk` |
| Below that | | `still` |
| Strong sink | `<= -4` m/s | `sink_strong`, no upper bound |
| Interior gap | `dt > 15` s | `gap` |
| Jump | `>= 400` m between points | `gap` |
| Minimum phase | 15 s | `flight`, `walk`, `still`, `gap` |
| Minimum sink phase | 5 s | `sink_strong` |

Other Stage 1 rules:

- Use `speed_kmh` when it is present. Otherwise distance over time. The bounding box never sets the label.
- Sink is considered only when the speed label would have been `flight`. Without `alt_m` there are no sink labels.
- Leading gap: from the window start to the first point. Interior gap: `dt > 15` s, or a jump. Trailing gap: from the last point to `end_unix`, always, even under 15 s. Do not fold a trailing gap into the previous phase.
- A thermal circle (high speed, small box) is `flight`. A spiral with flight speed and strong sink is `sink_strong`. Headwind cross-country may be labelled `walk`. That is accepted. Height above ground is out of scope.
- With `--verbose`, each I2 object may include `debug.stage1`: `version` `ss-stage1-v0.2`, `channel` `movement`, `segments[]` with `label`, `t_start`, `t_end`, `duration_s`, `evidence`. Omit missing evidence. Never write it as `0`. Segments cover the window with no holes. STDERR prints one line: `movement: label Ns | …`.

## Analysis — Stage 2 — judgement

Stage 2 is the second step inside Analysis. It reads the Stage 1 segments and optional `imok`. It does not change labels. `algo_version` is `ss-v0.3`.

Goal of this slice is not "crash while hiking".

1. If the last segment is `gap` and its own `duration_s <= 60`, ignore it for the judgement (upload delay). It stays in the Stage 1 trace. Interior gaps stay relevant. `window.duration_s` is not used for this check.
2. Coalesce the remaining trailing `still` and `gap` segments into one inactive tail. Order does not matter.
3. The last active phase is the last `flight`, `walk`, or `sink_strong` before that tail. If there is none, the rest of the window was inactive.
4. If `imok` is present and `imok.ok` is `false`, emit NOTOK: `critical_suspect`, `modifiers` `["notok"]`, uncertainty `low`, `action_class` `escalate`, regardless of tail or last active phase. Indicators follow the GPS table below as if there were no `imok`. Inactive tail empty → `movement`.
5. Otherwise, `imok.t` counts only when it lies in that tail, including a trailing gap that step 1 ignored. An OK statement (`imok.ok` omitted or `true`) in the inactive tail **can** downgrade a `critical_suspect` to `normal` (classic case: strong sink followed by stillness, then the pilot confirms they are okay). “May only downgrade” applies only when `imok.ok` is omitted or `true`.

| After the steps above | level | indicators | modifiers | uncertainty | action_class |
|---|---|---|---|---|---|
| `imok.ok` `false` | `critical_suspect` | GPS table (empty tail → `movement`) | `["notok"]` | `low` | `escalate` |
| Inactive tail empty | `normal` | `movement` | `[]` | `low` | `none` |
| OK `imok` in the inactive tail | `normal` | `movement` | `["imok"]` | `low` | `none` |
| No active phase, tail ends `gap` | `watch` | `no_data` | `[]` | `high` | `review` |
| No active phase, tail ends `still` | `watch` | `standstill` | `[]` | `high` | `review` |
| Last active `walk` | `normal` | `movement` | `[]` | `low` | `none` |
| Last active `sink_strong`, tail ends `still` | `critical_suspect` | `standstill` | `[]` | `medium` | `escalate` |
| Last active `sink_strong`, tail ends `gap` | `critical_suspect` | `no_data` | `[]` | `medium` | `escalate` |
| Last active `flight`, tail ends `still` | `watch` | `standstill` | `[]` | `high` | `review` |
| Last active `flight`, tail ends `gap` | `watch` | `no_data` | `[]` | `high` | `review` |

An earlier active phase does not count. There is no other expiry for `imok`. `warning` is a legal I2 level, and this slice never sets it.

`flight` then inactive, whether the tail ends in `still` or `gap`, is the same level: `watch`, uncertainty `high`. Landing, packing, radio loss, and a dead app are not separable here.

## I2 0.1

One object per session. Analysis does not know alarm channels. I2 does not carry names, phone numbers, or URLs.

| Field | Required | Meaning |
|---|---|---|
| `i2_version` | yes | `"0.1"` |
| `pipeline` | yes | `"ss"` or `"cs"` |
| `algo_version` | yes | Algorithm version that produced the result (e.g. `ss-v0.2` or `cs-v0.1`) |
| `session_id` | yes | Copied from I1, not interpreted |
| `window.end_unix`, `window.duration_s` | yes | Copied from I1 |
| `level` | yes | `normal`, `watch`, `warning`, or `critical_suspect` |
| `indicators` | yes | Subset of `no_data`, `standstill`, `movement`. This slice sets exactly one |
| `modifiers` | yes | List, may be empty. This slice sets at most one of `imok` or `notok` |
| `uncertainty` | yes | `low`, `medium`, or `high` |
| `action_class` | yes | `none`, `review`, or `escalate`. Not a channel |

```json
{
  "i2_version": "0.1",
  "pipeline": "ss",
  "algo_version": "ss-v0.3",
  "session_id": "example",
  "window": { "end_unix": 1710000600, "duration_s": 300 },
  "level": "watch",
  "indicators": ["standstill"],
  "modifiers": [],
  "uncertainty": "high",
  "action_class": "review"
}
```

Levels, in short:

| level | Meaning in this slice |
|---|---|
| `normal` | Tail empty, last active phase is `walk`, or fresh `imok` in the tail |
| `watch` | Whole window inactive, or inactive after `flight`. High uncertainty |
| `warning` | In the contract. Not assigned here |
| `critical_suspect` | Last active phase is `sink_strong`, then an inactive tail. Medium uncertainty |

## Fixtures

Synthetic only. `i1_ss_fixtures/`. No real tracks.

P1–P22 are the checked suite. `--self-test` reads those files and checks the table below. The Stage 1 column is the label list the self-test requires. A trailing `gap` may be present in the trace even when that column omits it. Stage 2 still sees it. Longer than 60 s, the tail ends in `gap`, so the indicator is `no_data`.

| ID | Stage 1 labels | level | indicators | modifiers | uncertainty | action_class | Why it is here |
|---|---|---|---|---|---|---|---|
| P1 | walk, still, gap | `normal` | `movement` | | `low` | `none` | Pause after walking |
| P2 | flight, still, gap | `watch` | `no_data` | | `high` | `review` | Inactive after flight |
| P3 | flight, sink_strong, still, gap | `critical_suspect` | `no_data` | | `medium` | `escalate` | Sink, then inactive |
| P4 | flight, gap | `watch` | `no_data` | | `high` | `review` | Flight, then gone |
| P5 | walk, gap | `normal` | `movement` | | `low` | `none` | Walk, then gap |
| P6 | flight, sink_strong, flight | `watch` | `no_data` | | `high` | `review` | Short sink, flight resumes, then a long trailing gap |
| P7 | flight | `watch` | `no_data` | | `high` | `review` | Flight, then a long trailing gap |
| P8 | still | `watch` | `no_data` | | `high` | `review` | Still, no earlier active phase, long trailing gap |
| P9 | gap | `watch` | `no_data` | | `high` | `review` | No points |
| P10 | flight, gap, flight | `normal` | `movement` | | `low` | `none` | Gap in the middle, flight resumes |
| P11 | flight | `watch` | `no_data` | | `high` | `review` | Thermal circle is `flight`, then a long trailing gap |
| P12 | sink_strong | `critical_suspect` | `no_data` | | `medium` | `escalate` | Spiral is sink, not flight; tail is gap |
| P13 | flight, sink_strong, flight | `watch` | `no_data` | | `high` | `review` | Sink shorter than 15 s horizontal, kept by the 5 s rule |
| P14 | flight | `watch` | `no_data` | | `high` | `review` | No `alt_m`, so no sink labels |
| P15 | walk | `normal` | `movement` | | `low` | `none` | 4–8 km/h over minutes; headwind accepted as walk |
| P16 | still, gap, still | `watch` | `no_data` | | `high` | `review` | 500 m jump is a gap, not flight |
| P17 | flight, still, gap | `normal` | `movement` | `imok` | `low` | `none` | Same track as P2, `imok.t` in the tail |
| P18 | flight, still, gap | `watch` | `no_data` | | `high` | `review` | Same track as P2, `imok.t` before the tail |
| P19 | flight, sink_strong, still, gap | `critical_suspect` | `no_data` | `notok` | `low` | `escalate` | P3 + `imok.ok` `false`, fresh `t` in tail |
| P20 | flight, sink_strong, still, gap | `critical_suspect` | `no_data` | `notok` | `low` | `escalate` | P3 + stale `imok.ok` `false` (still NOTOK) |
| P21 | flight, still, gap | `critical_suspect` | `no_data` | `notok` | `low` | `escalate` | P2 + `imok.ok` `false` |
| P22 | walk, still, gap | `critical_suspect` | `movement` | `notok` | `low` | `escalate` | P1 + `imok.ok` `false` |

`a7_single_object.json` is also checked, but only for file shape. It is one I1 object, not a JSON array. The self-test confirms the CLI accepts that shape and still returns one I2 object. The track inside is not a separate case.

`a1`–`a6` and `a8` are leftover samples from an earlier draft. The self-test does not open them. They are not part of this contract. The name `a8_v11_speed` does not mean a second schema.

## Real-world data tests

The tables above are the contract. This section is not. It is one replay, run after the fact. The tracks are not in this repository. `--self-test` does not check these numbers.

On 12 December 2026, `analyze_i1_ss.php` 1.0.0 was run on stored live-tracking GPS from one race day: Jura Hike & Fly, Swiss Championship 2026, day 1 (1 May 2026), with **15-minute** windows (`duration_s` 900). The default feeder window is **5 minutes** (`duration_s` 300) from script **1.0.2** onward. Judgement id was `ss-v0.2`, the rules in this document. Input was the track those athletes already sent for live tracking: time, position, and altitude when the app had it. No gyroscope. No accelerometer. No extra sensor. No extra action from the athlete. I'm OK was not part of this run.

Flagged means at least one window that day is `critical_suspect`. `watch` is not a flag.

67 athletes with a race track. 2 known crashes. 65 without.

| | crash | no crash |
|---|---|---|
| flagged | 2 | 4 |
| not flagged | 0 | 61 |

| Measure | Result |
|---|---|
| Recall | 2/2 (100%) |
| False negatives | 0 |
| False-positive rate | 4/65 (~6%) |
| Precision | 2/6 (about 1 in 3 flags was a crash) |

Both known crashes were found. Four other athletes would have been checked as well. All of them were asked to describe their landings. Two responded and described them as "hot" or "did spiral to loose height quickly".  Two did not respond. Principle: Prefer a spare check over a missed crash.

Two incidents is a small base. Crash tracks are rare, which is why the sample is small, and why zero misses on this day is not a guarantee. The first rule of this file still holds: the framework can hint at a possible emergency. It does not claim to detect or rule out accidents.

Even so, this is an early slice, and the result did not ask anything new of the athletes. From GPS that live tracking already collects, both known crashes were flagged, and 61 of 65 athletes with no crash stayed clear.

## Run / Test

PHP 8.0 or newer.

```text
php analyze_i1_ss.php --self-test
php analyze_i1_ss.php --in=path/to/i1.json --out=path/to/i2.json
php analyze_i1_ss.php --in=path/to/i1.json --verbose
```

`--self-test` prints `self-test ok` and exits 0 when P1–P22 and the single-object load match this document.

## Client-side pipeline (CS) – Version 1.0

This section documents the intended shape of the client-side analysis for the first version. It is deliberately kept close to the server-side pipeline.

**Key decisions for V1.0 CS:**

- Same default window length: 5 minutes (`duration_s` 300).
- `pipeline` value is `"cs"`.
- `i1_version` stays at `"2.0"` (no new major version for the first CS slice).
- The I2 schema is identical for both pipelines. The values of `pipeline` and `algo_version` are pipeline-specific. No separate I2-CS schema.
- Point structure is identical to I1-SS. No `horizontal_accuracy` (or similar) field in I1-CS — bad fixes are filtered already in the data generation step.
- No trailing gap handling: the client always knows whether fresh position data is still arriving. The 60-second “ignore short trailing gap” rule from Stage 2 therefore does not apply.
- `imok` **is** part of I1-CS (same structure and rules as in I1-SS). Omit the key when Data has no statement. A device Alarm may debounce a local check-in without writing it into I1-CS; that does not remove the field from the contract. The CS analysis must already process `imok` if present.
- Acceleration / IMU fields are **not** part of I1-CS in V1.0. They are left for later versions.
- Stage 1 and Stage 2 logic remain the same where possible. The only structural simplification is the absence of the trailing-gap case.

The I1-CS contract and the CS analysis logic (v1.0) are defined in this document. Later versions may add IMU data.

## I1-CS

`i1_version` is `"2.0"`. `pipeline` is `"cs"`. `speed_kmh` and `imok` are optional. Omit them when unknown.

| Field | Required | Meaning |
|-------|----------|---------|
| `i1_version` | yes | `"2.0"` |
| `pipeline` | yes | `"cs"` |
| `session_id` | yes | Opaque string |
| `window.end_unix` | yes | Right edge of the window, Unix seconds |
| `window.duration_s` | yes | Window length in seconds |
| `points` | yes | Ascending list, only inside `[end_unix − duration_s, end_unix]` |
| `points[].t` | yes | Unix seconds, absolute |
| `points[].lat`, `points[].lng` | yes | WGS84 decimal degrees |
| `points[].alt_m` | no | Metres. Omit if unknown |
| `points[].speed_kmh` | no | Ground speed, km/h. Omit if unknown |
| `imok` | no | Last known I'm OK for this session. Omit the key if there is none |
| `imok.t` | yes, if `imok` is present | Unix seconds, absolute. May be before the window |

I'm OK is data, not an alarm override. Analysis Stage 1 does not read it. Analysis Stage 2 may only downgrade. No statement is not evidence of an accident. One object, not a list. No location on the tap. Presence of `imok` means OK. See [What belongs in I1](#what-belongs-in-i1).

Not in this slice: course, horizontal accuracy, height above ground, nearby pilots, IMU, names, phone numbers, or alarm-channel fields. Do not send those as empty keys.

```json
{
  "i1_version": "2.0",
  "pipeline": "cs",
  "session_id": "example",
  "window": { "end_unix": 1710000600, "duration_s": 300 },
  "points": [
    { "t": 1710000000, "lat": 46.82101, "lng": 8.40212, "speed_kmh": 28 }
  ]
}
```

With I'm OK. Without a statement, omit `imok`:

```json
{
  "i1_version": "2.0",
  "pipeline": "cs",
  "session_id": "example",
  "window": { "end_unix": 1710000600, "duration_s": 300 },
  "points": [
    { "t": 1710000000, "lat": 46.82101, "lng": 8.40212, "speed_kmh": 28 }
  ],
  "imok": { "t": 1710000500 }
}
```

## Analysis — Stage 1 — movement trace (CS)

Stage 1 for the client-side pipeline uses the same movement labels and thresholds as the server-side implementation (`ss-stage1-v0.2` / `cs-stage1-v0.1`).

The main difference is the absence of the trailing gap:

- Leading gap and interior gaps (including jumps ≥ 400 m) are handled exactly as on the server side.
- There is **no trailing gap** concept on the client. The device always knows whether fresh GPS data is still arriving. Therefore the rule “ignore trailing gap ≤ 60 s” does not apply.
- All other Stage 1 rules (speed thresholds, sink detection, minimum phase durations, priority order) remain unchanged.

## Analysis — Stage 2 — judgement (CS)

Stage 2 for CS is intentionally kept very close to the server-side logic (`ss-v0.3` / `cs-v0.1`). I1 2.1 `imok.ok` and the NOTOK Stage 2 rule apply to I1-SS only. On the client, I'm OK / not OK is handled in Alarm, not in this analysis slice.

Key differences and simplifications:

- Because there is no trailing gap on the client, the 60-second “ignore short trailing gap” rule from Step 1 of the SS judgement is removed.
- The coalescence of an inactive tail and the determination of the last active phase stay the same.
- `imok.t` is evaluated exactly as on the server side (only counts if it lies in the inactive tail).
- The resulting level / indicators / uncertainty / action_class table is identical to the server-side table.

All other rules (`warning` level remains unused in this slice, etc.) apply unchanged.

## CS Fixtures

Synthetic only. `i1_cs_fixtures/`. No real tracks.

C1–C18 are the checked suite for `analyze_i1_cs.php --self-test`. Each case is derived from the matching SS fixture P1–P18 by dropping the server upload trailing gap: the window ends on the last GPS point, with `duration_s` shortened so the window left edge is unchanged. Interior gaps and jumps behave like SS. Stage 1 does not emit a trailing `gap` segment on CS.

Each fixture file is one I1 object (not a JSON array). The SS suite uses an array wrapper for the same tracks; shape loading is covered by `ca7_single_object.json`, analogous to `a7_single_object.json` on SS.

| ID | File | Stage 1 labels | level | indicators | modifiers | uncertainty | action_class | Notes (vs matching SS case) |
|---|---|---|---|---|---|---|---|---|
| C1 | `c1_walk_still.json` | walk, still | `normal` | `movement` | | `low` | `none` | Same as P1 |
| C2 | `c2_flight_still.json` | flight, still | `watch` | `standstill` | | `high` | `review` | P2: no trailing gap → `standstill` not `no_data` |
| C3 | `c3_flight_sink_still.json` | flight, sink_strong, still | `critical_suspect` | `standstill` | | `medium` | `escalate` | P3: inactive tail ends `still` |
| C4 | `c4_flight_end.json` | flight | `normal` | `movement` | | `low` | `none` | P4: data to end of flight; P4 SS ends with long gap |
| C5 | `c5_walk_end.json` | walk | `normal` | `movement` | | `low` | `none` | Same as P5 |
| C6 | `c6_flight_sink_flight.json` | flight, sink_strong, flight | `normal` | `movement` | | `low` | `none` | P6: flight at window end |
| C7 | `c7_flight_active.json` | flight | `normal` | `movement` | | `low` | `none` | P7: active flight at end |
| C8 | `c8_still_only.json` | still | `watch` | `standstill` | | `high` | `review` | P8: `standstill` not `no_data` |
| C9 | `c9_gap_only.json` | gap | `watch` | `no_data` | | `high` | `review` | Same as P9 |
| C10 | `c10_flight_gap_flight.json` | flight, gap, flight | `normal` | `movement` | | `low` | `none` | Same as P10 |
| C11 | `c11_thermal_circle_flight.json` | flight | `normal` | `movement` | | `low` | `none` | P11: flight to window end |
| C12 | `c12_sink_strong_spiral.json` | sink_strong | `normal` | `movement` | | `low` | `none` | P12: spiral still in progress; P12 SS tail is gap |
| C13 | `c13_sink_between_flight.json` | flight, sink_strong, flight | `normal` | `movement` | | `low` | `none` | P13: ends in flight |
| C14 | `c14_no_sink_without_alt.json` | flight | `normal` | `movement` | | `low` | `none` | P14: flight to window end |
| C15 | `c15_walk_headwind.json` | walk | `normal` | `movement` | | `low` | `none` | Same as P15 |
| C16 | `c16_gps_jump_gap.json` | still, gap, still | `watch` | `standstill` | | `high` | `review` | P16: tail ends `still`; P16 SS adds trailing gap → `no_data` |
| C17 | `c17_flight_still_imok_fresh.json` | flight, still | `normal` | `movement` | `imok` | `low` | `none` | P17: `imok.t` placed in still tail (no long post-still gap) |
| C18 | `c18_flight_still_imok_stale.json` | flight, still | `watch` | `standstill` | | `high` | `review` | P18: stale `imok`; P18 SS indicator `no_data` from trailing gap |

`ca7_single_object.json` is checked only for file shape (single I1 object). The track inside mirrors `a7_single_object.json` with `pipeline` `"cs"` and a window trimmed to the last point.

The full suite lives in `i1_cs_fixtures/`.

## Licence

MIT. See [LICENSE](LICENSE).
