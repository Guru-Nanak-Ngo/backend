# Nurse Triage & Vital Signs

After a registered patient is **checked in** (which opens their [visit](visits.md)), they wait at the **nurse station**. The nurse records vital signs, and the system scores them and **suggests a triage priority**. The nurse confirms it, or overrides it with a reason. The patient then moves into the **doctor's queue**, ordered by priority.

```mermaid
flowchart LR
    R[Registered] --> C[Check-in → visit opened]
    C --> T[Triage queue]
    T --> V[Record vitals]
    V --> S[Score + flags → suggested priority]
    S --> P{Nurse confirms / overrides}
    P --> D[Doctor queue: emergency → urgent → standard]
    D --> X[Start consultation]
```

- **The doctor can't start the consultation until triage is done**: 422 `"The patient has not been triaged yet. A nurse must record vitals and set the priority first."`. An admin can switch this off with the setting `triage.require_before_consultation`.
- Appointments show `record_vitals` in `allowed_actions` until triage is done, and `start` only after it. Visits show `record_vitals` and `complete_triage`.
- Vitals are **append-only**. A correction or a repeat observation (for example on a ward) is simply a new reading. Every reading is audited.

Permissions:

| Permission | Allows | Default roles |
|---|---|---|
| `vitals.record` | record vitals | nurse, doctor |
| `vitals.view` | view vitals history | nurse, doctor, admins |
| `triage.perform` | confirm or override the priority | nurse |
| `triage.view` | triage queue | nurse, doctor, receptionist, admins |

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/triage/queue?department=` | `triage.view` |
| POST | `/api/v1/visits/{id}/vitals` | `vitals.record` |
| GET | `/api/v1/visits/{id}/vitals` | `vitals.view` |
| POST | `/api/v1/visits/{id}/triage` | `triage.perform` |
| GET | `/api/v1/patients/{id}/vitals` | `vitals.view` (latest 50, all visits) |
| GET | `/api/v1/appointments/doctor-queue` | `appointments.view` |

---

## GET `/triage/queue`

Active visits still waiting for triage, oldest arrival first. Returns [visit objects](visits.md) with `meta.count`. Each visit includes `triage` and `latest_vitals`.

## POST `/visits/{id}/vitals`

Send any measurements you have; at least one is required. Values outside plausible ranges are rejected, to catch typos.

| Field | Unit | Allowed range |
|---|---|---|
| `temperature_c` | °C | 30–45 |
| `pulse_bpm` | beats/min | 20–250 |
| `respiratory_rate` | breaths/min | 4–80 |
| `systolic_bp` + `diastolic_bp` | mmHg | 50–300 / 20–200 (both together, diastolic < systolic) |
| `spo2` | % | 50–100 |
| `on_supplemental_oxygen` | bool | |
| `weight_kg` | kg | 0.3–400 |
| `height_cm` | cm | 20–250 (BMI is calculated when weight and height are both given) |
| `pain_score` | 0–10 | |
| `blood_glucose_mmol` | mmol/L | 0.5–40 |
| `muac_cm` | cm | 5–50 (children) |
| `consciousness` | ACVPU | `alert` \| `new_confusion` \| `voice` \| `pain` \| `unresponsive` |
| `notes` | | ≤2000 |
| `chief_complaint` | | ≤500, saved on the visit |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/visits/01jh.../vitals \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"temperature_c":39.4,"pulse_bpm":126,"respiratory_rate":26,"systolic_bp":98,"diastolic_bp":60,"spo2":90,"consciousness":"alert","chief_complaint":"Difficulty breathing"}'
```

**201** `"Vitals recorded. 4 abnormal value(s) flagged."`

```json
{
  "data": {
    "id": "01jp...",
    "recorded_at": "2026-11-30T08:20:00+03:00",
    "recorded_by": "Nurse",
    "temperature_c": 39.4, "pulse_bpm": 126, "respiratory_rate": 26,
    "blood_pressure": { "systolic": 98, "diastolic": 60, "display": "98/60" },
    "spo2": 90, "on_supplemental_oxygen": false,
    "weight_kg": null, "height_cm": null, "bmi": null, "pain_score": null, "blood_glucose_mmol": null, "muac_cm": null,
    "consciousness": "alert", "notes": null,
    "early_warning_score": 11,
    "warning_level": "high",
    "flags": [
      { "field": "temperature_c", "severity": "warning", "message": "Fever (≥ 38 °C)" },
      { "field": "spo2", "severity": "warning", "message": "Low oxygen saturation (SpO₂ < 94%)" },
      { "field": "pulse_bpm", "severity": "warning", "message": "Tachycardia (> 100 bpm)" },
      { "field": "respiratory_rate", "severity": "warning", "message": "Fast breathing (> 20 /min)" }
    ],
    "suggested_priority": "emergency"
  }
}
```

| Status | Message |
|---|---|
| 422 | `Temperature must be between 30 and 45 °C. Check for a typo.` / `Diastolic pressure must be lower than systolic.` |
| 422 | `Record at least one measurement.` |
| 422 | `Vitals can only be recorded for an active visit.` |

### How the score and suggestion work

- **Adults (16+): NEWS2**, the National Early Warning Score 2 (scale 1). It scores respiratory rate, SpO₂, supplemental oxygen, temperature, systolic BP, pulse and consciousness:

| NEWS2 | `warning_level` |
|---|---|
| 0–4 | `low` |
| any single parameter scoring 3 | `low_medium` |
| 5–6 | `medium` |
| 7+ | `high` |

- **Children:** NEWS2 isn't validated for them, so `early_warning_score` is `null` and only the red-flag checks apply.
- **Flags** mark individual abnormal values. `critical` flags:
  - temperature ≥ 40 °C or < 35 °C
  - SpO₂ < 90%
  - BP ≥ 180/120 or systolic < 90
  - pulse ≥ 130 or ≤ 40
  - respiratory rate ≥ 30 or ≤ 8
  - reduced consciousness
  - glucose < 3.0 or > 20 mmol/L
  - MUAC < 11.5 cm (under 5s)
- `warning` flags cover fever ≥ 38, SpO₂ < 94, BP ≥ 140/90, pulse > 100 or < 50, respiratory rate > 20, glucose < 3.9 or > 11.1, pain ≥ 7, and MUAC < 12.5.
- **Suggested priority:**
  - `emergency` if there's any critical flag or NEWS2 is high
  - `urgent` if there's any warning flag or NEWS2 is medium or low-medium
  - otherwise `standard`

> The score supports the nurse's decision; it doesn't make it. The nurse always confirms the priority.

## POST `/visits/{id}/triage`

| Field | Rules |
|---|---|
| `priority` | required `emergency` \| `urgent` \| `standard` |
| `override_reason` | **required when `priority` differs from the latest suggestion** |
| `chief_complaint` | optional |

**200** `"Triage completed. The patient is now in the doctor's queue."` returns the visit, including:

```json
"triage": {
  "status": "done", "priority": "urgent", "suggested_priority": "standard",
  "override_reason": "Severe abdominal pain, guarding", "chief_complaint": "Abdominal pain",
  "triaged_at": "2026-11-30T08:25:00+03:00", "early_warning_score": 1, "warning_level": "low",
  "flags": [], "latest_vitals_at": "2026-11-30T08:20:00+03:00"
}
```

| Status | Message |
|---|---|
| 422 | `Record the patient's vitals before completing triage.` |
| 422 | `The suggested priority is standard. Give a reason to choose urgent instead.` |

You can triage again later (for example if the patient deteriorates while waiting). Each triage writes a `triage_completed` audit entry.

## GET `/appointments/doctor-queue`

Query: `date` (default today), `practitioner` (ULID), and `mine=1` for the signed-in doctor's own list.

```json
{
  "data": {
    "queue": [
      { "appointment": { "id": "01je...", "reference": "APT-7K3QX9", "status": { "value": "checked_in" }, "queue_number": 3, "patient": { "full_name": "...", "...": "..." }, "allowed_actions": ["start"], "...": "..." },
        "triage": { "status": "done", "priority": "emergency", "early_warning_score": 7, "warning_level": "high", "flags": [ "..." ], "chief_complaint": "Difficulty breathing" } }
    ],
    "awaiting_triage": [ { "appointment": { "...": "..." }, "triage": { "status": "pending", "...": null } } ]
  }
}
```

The `queue` is ordered as follows: the patient currently in consultation first, then **emergency → urgent → standard**, then by check-in time within each priority. `awaiting_triage` lists checked-in patients the nurse hasn't triaged yet.
