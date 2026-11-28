# Consultations & AI Notes ("Take Notes")

When the doctor **starts the consultation** (`POST /appointments/{id}/start`, which needs a [triaged](triage.md) patient), the system opens a **consultation session**. The doctor's phone runs the **Take Notes** screen of the mobile app:

1. It **joins** the session with `GET /consultations/active`.
2. The doctor confirms the patient **consents** to recording.
3. The app turns the **microphone on** and streams short audio chunks to `POST /consultations/{id}/audio`. Each chunk is transcribed by Azure Speech (English or Swahili), and **the audio is deleted immediately**.
4. When the doctor taps **Stop**, **Claude** drafts structured notes from the transcript, the nurse's vitals and the triage.
5. The doctor reviews, edits and **signs**. Only signed notes are part of the medical record.

```mermaid
sequenceDiagram
    participant Doc as Doctor (web/app)
    participant App as Take Notes app
    participant API as Backend
    participant STT as Azure Speech
    participant AI as Claude
    Doc->>API: POST /appointments/{id}/start
    App->>API: GET /consultations/active
    App->>API: POST /consultations/{id}/consent
    loop every ~10 s while recording
        App->>API: POST /consultations/{id}/audio (chunk, sequence)
        API->>STT: transcribe chunk
        STT-->>API: text
        API-->>App: {sequence, text}
    end
    App->>API: POST /consultations/{id}/stop
    API-->>App: 202 processing
    API->>AI: transcript + vitals → structured notes
    App->>API: GET /consultations/{id} (poll) → draft_ready
    App->>API: PATCH /consultations/{id}/notes (edits)
    App->>API: POST /consultations/{id}/sign
```

## Setup (administrator)

Configure everything in **Settings › AI** (`/settings/ai`; see [settings.md](settings.md)):
1. Paste the **Anthropic API key** and choose the **Claude model**. The default, Claude Opus 5.5, gives the best notes.
2. Paste the **Azure Speech key** and set its **region** (default `southafricanorth`).
3. Set the default language: `en-KE` or `sw-KE`. The doctor can change it per consultation.
4. Test both connections (`POST /settings/ai/test-claude`, `POST /settings/ai/test-speech`), then turn on **`notes_enabled`**.

While `notes_enabled` is off, consultations still work: doctors type notes (`/transcript`) or write the note form directly, but nothing is sent to Azure or Claude.

## Session status

| `status` | Meaning | `allowed_actions` (own doctor) |
|---|---|---|
| `awaiting_consent` | Session open, mic not allowed yet | `confirm_consent` |
| `recording` | Mic streaming allowed | `stream_audio`, `add_text`, `pause`, `stop`, `generate_draft` |
| `paused` | Mic must stay off | `resume`, `add_text`, `stop` |
| `processing` | Claude is writing the draft | — (poll) |
| `draft_ready` | Draft (or blank form) ready for review | `edit_notes`, `generate_draft`, `sign` |
| `failed` | Draft generation failed (`ai.error` explains why) | `generate_draft`, `edit_notes`, `sign` |
| `signed` | Final and immutable | — |
| `cancelled` | The appointment was cancelled | — |

Completing the appointment while a session is still live stops it automatically, and a draft is generated. Cancelling the appointment cancels the session.

Permissions:
- `consultations.view`: doctor, nurse, admins
- `consultations.conduct` and `consultations.sign`: doctors, and **only the doctor running that consultation** (anyone else gets 403)

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/consultations/active` | **Join:** the signed-in doctor's current session |
| GET | `/api/v1/consultations/{id}` | Full session: transcript, notes, context |
| GET | `/api/v1/appointments/{id}/consultation` | The session of an appointment |
| POST | `/api/v1/consultations/{id}/consent` | Confirm patient consent, which enables the mic |
| POST | `/api/v1/consultations/{id}/audio` | **Streaming endpoint:** one audio chunk (240/min) |
| POST | `/api/v1/consultations/{id}/transcript` | Add typed or dictated text |
| POST | `/api/v1/consultations/{id}/pause` · `/resume` | |
| POST | `/api/v1/consultations/{id}/stop` | End the session, then the AI draft |
| POST | `/api/v1/consultations/{id}/draft` | Mid-session draft, or regenerate |
| PATCH | `/api/v1/consultations/{id}/notes` | Edit the draft |
| POST | `/api/v1/consultations/{id}/sign` | Sign (optionally complete the appointment) |
| GET | `/api/v1/patients/{id}/consultations` | Patient's signed consultation history |

---

## GET `/consultations/active`

```json
{
  "data": {
    "id": "01jq...",
    "status": "awaiting_consent",
    "language": "en-KE",
    "appointment": { "id": "01je...", "reference": "APT-7K3QX9", "start_at": "2026-11-30T09:00:00+03:00", "status": "in_progress" },
    "patient": { "id": "01jd...", "patient_no": "GNH-000123", "full_name": "Wanjiku Kamau", "gender": "female", "age": 36 },
    "practitioner": { "id": "01jdy...", "name": "Dr. Asha Kaur" },
    "context": {
      "visit_no": "V-000042",
      "triage": { "status": "done", "priority": "urgent", "chief_complaint": "Fever", "early_warning_score": 2, "flags": [ { "message": "Fever (≥ 38 °C)" } ], "...": "..." },
      "latest_vitals": { "temperature_c": 38.6, "pulse_bpm": 104, "blood_pressure": { "display": "124/80" }, "spo2": 97, "...": "..." }
    },
    "consent": { "confirmed": false, "confirmed_at": null },
    "started_at": "2026-11-30T09:05:00+03:00",
    "ended_at": null,
    "next_sequence": 0,
    "transcript": { "text": "", "segments": [] },
    "draft_notes": null,
    "final_notes": null,
    "ai": { "model": null, "generated_at": null, "error": null },
    "signed": null,
    "allowed_actions": ["confirm_consent"]
  }
}
```

**404** `"No active consultation. Start one from the doctor queue."` means there's nothing to join; show a "waiting" state and poll every few seconds. The response includes sessions that are recording, paused, processing or awaiting review (`draft_ready` / `failed`), so the app can also resume the review screen.

## POST `/consultations/{id}/consent`

Body: `{"confirmed": true, "language": "sw-KE"}` (`language` optional, `en-KE` or `sw-KE`).
- **200** `"Consent recorded. You can start recording."` and the status becomes `recording`. Consent is written to the audit log.
- **422** if `confirmed` isn't true (`"Confirm that the patient agreed to the consultation being recorded."`).

> **Data protection:** ask the patient before recording. Audio is never stored. The transcript is processed by Microsoft Azure Speech, and the notes are generated by Anthropic Claude. Transcript text never appears in audit logs.

## POST `/consultations/{id}/audio`: streaming endpoint

`multipart/form-data`:

| Field | Rules |
|---|---|
| `chunk` | the audio file: **16 kHz mono WAV (PCM 16-bit)** or **OGG/Opus**, ≤ 1 MB (~30 s) |
| `sequence` | integer, starting at `0` (use `next_sequence`) and increasing by 1 per chunk |
| `duration_ms` | optional, ≤ 30000 |

```bash
curl -X POST https://nanak-api.techlup.co.ke/api/v1/consultations/01jq.../audio \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN" \
  -F "chunk=@chunk-0003.wav;type=audio/wav" -F "sequence=3" -F "duration_ms=10000"
```

**201** `"Chunk transcribed."`

```json
{ "data": { "sequence": 3, "text": "Fever for two days with headache.", "duplicate": false, "next_sequence": 4 } }
```

Silence returns `text: ""`, which isn't an error.

**Retries are safe.** Re-sending a `sequence` that was already stored returns **200** `"Chunk already received."` with `duplicate: true`, and it isn't transcribed again.

| Status | Message | App should |
|---|---|---|
| 422 | `Confirm the patient has consented to recording before turning the microphone on.` | show the consent prompt |
| 422 | `The consultation is paused. Resume it to keep recording.` | stop sending |
| 422 | `This consultation is no longer recording.` | stop the mic |
| 422 | `AI consultation notes are turned off. Type your notes instead, or ask an administrator to enable them.` | switch to typing |
| 422 | `errors.chunk`: `Audio chunks must be 1 MB or smaller...` / `Send 16 kHz mono WAV (PCM) or OGG/Opus audio.` | fix the recorder settings |
| 502 | `Transcription failed. The app will retry this audio chunk.` | retry the same `sequence` with backoff |
| 503 | `Could not reach Azure Speech...` | retry later, keep chunks queued |
| 429 | rate limited | slow down |

## POST `/consultations/{id}/transcript`

Body: `{"text": "Throat erythematous, no exudate.", "sequence": 4}`. `sequence` is optional and defaults to the next one. Use it for typed observations or as a fallback when the mic fails. It's allowed while recording or paused.

## POST `/consultations/{id}/pause` · `/resume` · `/stop`

- `stop` with AI enabled and a transcript: **202** `"Consultation stopped. Claude is drafting the notes."` and the status becomes `processing`.
- **Poll `GET /consultations/{id}`** every 2–3 seconds until `draft_ready`. A draft usually takes 10–60 seconds. If it ends up `failed`, `ai.error` explains why, e.g. `"Claude is rate limited right now. Try again in a minute."`.
- `stop` with AI off or nothing recorded: **200** `"Consultation stopped. Write the notes and sign them."` with a blank `draft_notes` form, and the status becomes `draft_ready`.

## POST `/consultations/{id}/draft`

While recording or paused, this produces a **mid-session draft** and the session keeps recording; poll to see `draft_notes` update. After stopping, it **regenerates** the draft (status `processing`). Returns **202**. Returns 422 when AI is off or nothing has been recorded.

## Notes format (`draft_notes` / `final_notes`)

```json
{
  "chief_complaint": "Fever and sore throat for 2 days",
  "history_of_present_illness": "...",
  "examination": "Pharynx erythematous, no exudate.",
  "assessment": "Acute pharyngitis, likely viral.",
  "diagnoses": [ { "description": "Acute pharyngitis", "icd10": "J02.9", "certainty": "provisional" } ],
  "plan": "Symptomatic management.",
  "medications": [ { "name": "Paracetamol", "dose": "1 g", "route": "oral", "frequency": "three times daily", "duration": "3 days" } ],
  "investigations": ["Full blood count"],
  "follow_up": "Review in 3 days if not improving.",
  "patient_advice": "Drink plenty of fluids.",
  "red_flags": ["Temperature 38.6 °C"],
  "missing_information": ["Temperature trend at home not documented"]
}
```

`certainty` is `confirmed`, `provisional` or `differential`.

Claude is instructed to use **only** what was said or measured. It writes "Not documented" rather than inventing findings, and lists gaps in `missing_information`. Show `missing_information` and `red_flags` prominently on the review screen. The transcript may mix English and Swahili, but the notes are always written in English.

## PATCH `/consultations/{id}/notes`

Send any fields from the notes format. Lists such as `diagnoses` and `medications` replace the existing list. Allowed when the status is `draft_ready` or `failed`.

| Status | Message |
|---|---|
| 422 | `Stop the consultation before editing or signing the notes.` |
| 422 | `The AI draft is still being written. Try again in a moment.` |
| 422 | `Signed notes cannot be changed.` |

## POST `/consultations/{id}/sign`

Body: `{"complete_appointment": true}` (optional) also completes the appointment.
- **200** `"Consultation notes signed."` Then `final_notes` is set, `status: signed`, and `signed: {by, at}`.
- **422** `"Add at least an assessment or a plan before signing."`
- The audit log records whether the notes were AI-assisted, and which model wrote them.

---

## Flutter guide: Take Notes screen

1. **Join.** Poll `GET /consultations/active` every ~3 s on the Take Notes screen until you get a 200. Show the patient banner (name, age, triage priority, flags, latest vitals) from `patient` and `context`.
2. **Consent.** When `status == awaiting_consent`, show a full-screen prompt: "Has the patient agreed to this consultation being recorded?" → `POST /consent` (with the language toggle EN / SW).
3. **Record.** Use a recorder that outputs **16 kHz, mono, 16-bit PCM WAV**. For example, the `record` package with `RecordConfig(encoder: AudioEncoder.wav, sampleRate: 16000, numChannels: 1)`.
   - Rotate files every **~10 seconds**: stop, start a new file, and upload the finished one.
4. **Upload queue.** Keep a local FIFO of `(sequence, filePath)`. Start at `next_sequence` and increment by 1 per chunk.
   - Upload with `multipart/form-data` (`chunk`, `sequence`, `duration_ms`).
   - Delete the local file only after a 200 or 201.
   - On a network error, 502 or 503, keep it and retry with exponential backoff (2 s, 4 s, 8 s… max 60 s). Reusing the same `sequence` is safe.
   - Append each returned `text` to a live transcript view.
5. **Pause / resume / typed notes.** Buttons map to `/pause`, `/resume` and `/transcript`. Stop the recorder while paused.
6. **Stop.** Flush the upload queue first, so every chunk is accepted, then `POST /stop`. Show "Claude is writing the notes…" and poll `GET /consultations/{id}` until `draft_ready` or `failed`.
7. **Review and sign.** Render `draft_notes` as an editable form. Save edits with `PATCH /notes`, then `POST /sign` with `complete_appointment: true` to finish the visit.
8. **Background and screen lock.** Keep the mic and uploads in a foreground service (Android) or a background audio mode (iOS) during a consultation. If the app restarts, call `GET /consultations/active` again and continue from `next_sequence`.
