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

Server-side (SS) and a future client-side (CS) pipeline share the idea. They are not clones. CS would see denser device data. SS sees a thinned, delayed track window. The same event may be `watch` on the server and something else on a device. That is expected.

## What this repository owns

- I1-SS 1.2
- I2 fields 0.1
- SS-Analysis: file in, file out, no database (`analyze_i1_ss.php`)
- Synthetic fixtures and the expectations checked by `--self-test`

Not here: tracking apps, live maps, race backends, databases, credentials, personal flight or user data, data adapters, alarm adapters.

Not started: I1-CS, IMU, nearby-pilot summaries, client analysis.

## Rules that apply to both contracts

- Unknown fields are ignored.
- A missing value is omitted. Never write it as `0`.
- A new optional field is a 1.x bump. A rename, a unit change, or a new required field is 2.0.
- No real names, phone numbers, or other people's tracks.
- `session_id` is an opaque string. Analysis does not interpret it.
- One package is one session and one window. Input may be one JSON object or an array of objects. Output is always an array of I2 objects, same order.
- Invalid I1 produces no I2. The CLI exits with an error.

Default window length is **5 minutes** (`duration_s` 300). Analysis reads the length from the package. It does not hard-code it.

Times are absolute Unix seconds. Not deltas from `end_unix`.

## I1-SS

`i1_version` is `"1.2"`. `speed_kmh` and `imok` are optional fields of that version. Omit them when unknown. That is not an older schema.

| Field | Required | Meaning |
|---|---|---|
| `i1_version` | yes | `"1.2"` |
| `pipeline` | yes | `"ss"` |
| `session_id` | yes | Opaque string |
| `window.end_unix` | yes | Right edge of the window, Unix seconds |
| `window.duration_s` | yes | Window length in seconds |
| `points` | yes | Ascending list, only inside `[end_unix − duration_s, end_unix]` |
| `points[].t` | yes | Unix seconds, absolute |
| `points[].lat`, `points[].lng` | yes | WGS84 decimal degrees |
| `points[].alt_m` | no | Metres. Omit if unknown |
| `points[].speed_kmh` | no | Ground speed, km/h. Omit if unknown |
| `last_fix_before_window` | yes | Last point before the window, same point shape, or `null` |
| `imok` | no | Last known I'm OK for this session. Omit the key if there is none |
| `imok.t` | yes, if `imok` is present | Unix seconds, absolute. May be before the window |

`points: []` and `last_fix_before_window: null` means Data has no older point. No extra flag.

I'm OK is data, not an alarm override. Data passes the last known statement and does not drop it for being old. Analysis Stage 1 does not read it. Analysis Stage 2 may only downgrade. No statement is not evidence of an accident. One object, not a list. No location on the tap.

Not in this slice: course, horizontal accuracy, height above ground, nearby pilots, IMU. Do not send those as empty keys.

```json
{
  "i1_version": "1.2",
  "pipeline": "ss",
  "session_id": "example",
  "window": { "end_unix": 1710000600, "duration_s": 300 },
  "points": [
    { "t": 1710000000, "lat": 46.82101, "lng": 8.40212, "speed_kmh": 28 }
  ],
  "last_fix_before_window": null
}
```

With I'm OK. Without a statement, omit `imok`:

```json
{
  "i1_version": "1.2",
  "pipeline": "ss",
  "session_id": "example",
  "window": { "end_unix": 1710000600, "duration_s": 300 },
  "points": [
    { "t": 1710000000, "lat": 46.82101, "lng": 8.40212, "speed_kmh": 28 }
  ],
  "last_fix_before_window": null,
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

Stage 2 is the second step inside Analysis. It reads the Stage 1 segments and optional `imok`. It does not change labels. `algo_version` is `ss-v0.2`.

Goal of this slice is not "crash while hiking".

1. If the last segment is `gap` and `duration_s <= 60`, ignore it for the judgement (upload delay). It stays in the Stage 1 trace. Interior gaps stay relevant.
2. Coalesce the remaining trailing `still` and `gap` segments into one inactive tail. Order does not matter.
3. The last active phase is the last `flight`, `walk`, or `sink_strong` before that tail. If there is none, the rest of the window was inactive.
4. `imok.t` counts only when it lies in that tail, including a trailing gap that step 1 ignored.

| After the steps above | level | indicators | modifiers | uncertainty | action_class |
|---|---|---|---|---|---|
| Inactive tail empty | `normal` | `movement` | `[]` | `low` | `none` |
| `imok` in the inactive tail | `normal` | `movement` | `["imok"]` | `low` | `none` |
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

One object per session. Analysis does not know alarm channels.

| Field | Required | Meaning |
|---|---|---|
| `i2_version` | yes | `"0.1"` |
| `pipeline` | yes | `"ss"` |
| `algo_version` | yes | `"ss-v0.2"` |
| `session_id` | yes | Copied from I1, not interpreted |
| `window.end_unix`, `window.duration_s` | yes | Copied from I1 |
| `level` | yes | `normal`, `watch`, `warning`, or `critical_suspect` |
| `indicators` | yes | Subset of `no_data`, `standstill`, `movement`. This slice sets exactly one |
| `modifiers` | yes | List, may be empty. This slice sets at most `imok` |
| `uncertainty` | yes | `low`, `medium`, or `high` |
| `action_class` | yes | `none`, `review`, or `escalate`. Not a channel |

```json
{
  "i2_version": "0.1",
  "pipeline": "ss",
  "algo_version": "ss-v0.2",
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

P1–P18 are the checked suite. `--self-test` reads those files and checks the table below. The Stage 1 column is the label list the self-test requires. A trailing `gap` may be present in the trace even when that column omits it. Stage 2 still sees it. Longer than 60 s, the tail ends in `gap`, so the indicator is `no_data`.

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

Both known crashes were found. Four other athletes would have been checked as well. Prefer a spare check over a missed crash.

Two incidents is a small base. Crash tracks are rare, which is why the sample is small, and why zero misses on this day is not a guarantee. The first rule of this file still holds: the framework can hint at a possible emergency. It does not claim to detect or rule out accidents.

Even so, this is an early slice, and the result did not ask anything new of the athletes. From GPS that live tracking already collects, both known crashes were flagged, and 61 of 65 athletes with no crash stayed clear.

## Run

PHP 8.0 or newer.

```text
php analyze_i1_ss.php --self-test
php analyze_i1_ss.php --in=path/to/i1.json --out=path/to/i2.json
php analyze_i1_ss.php --in=path/to/i1.json --verbose
```

`--self-test` prints `self-test ok` and exits 0 when P1–P18 and the single-object load match this document.

## Licence

MIT. See [LICENSE](LICENSE).
