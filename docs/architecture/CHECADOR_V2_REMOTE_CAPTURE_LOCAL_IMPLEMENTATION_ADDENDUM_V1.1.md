# CHECADOR V2 — Remote capture local implementation addendum V1.1

**Status:** Local implementation record; awaiting local schema and runtime enablement. Not a production deployment authorization.<br>
**Scope:** Portal3 local and API V2 local; the four Portal + Telegram capture commands.<br>
**Frozen source:** `CHECADOR_V2_PORTAL_TELEGRAM_CAPTURE_CHANNEL_ADDENDUM_V1.0.md` remains unchanged.

## 1. Scope and compatibility

This version records the local implementation authorized by REMOTE-FINAL. It does not rewrite or replace the frozen V1.0 contract, Architecture Freeze, `op_token_telegram`, the existing Telegram bot, Lector, J1/J2, or the biometric capture flow. It grants no production or Plesk activation.

Portal3 continues to use SQL for administrative/read projections. Its only API calls for this feature are the exact four POST commands under `/api/v2/portal-capture`: create operation, issue challenge, confirm, and recover that operation's result. No general API reads or direct Portal3 writes to raw marks are introduced.

## 2. Local transport boundary

The API requires HTTPS for non-loopback requests and never trusts forwarded-protocol headers as evidence of TLS. HTTP is accepted only when all of these hold: `APP_ENV` is local/development/testing, the direct peer is `127.0.0.1` or `::1`, and `Host` is a loopback literal (`127.0.0.1`, `::1`, or `localhost`). Portal3's local capture client is narrower: its API base must use a loopback IP literal. The feature additionally requires its local-only enablement flags and dedicated server-side HMAC/OTP keys. This exception is for the owner's local loopback runtime only; it does not authorize HTTP on a LAN, Plesk, or production.

## 3. Identity, Telegram and confirmation

The authenticated active Portal3 account must resolve to exactly one active REMOTE-03 worker identity, active RH worker, one current canonical locality assignment, one effective individual remote authorization for that locality, and the latest unique verified Telegram association. No identifier or personal data is inferred. The browser never receives `chat_id`, OTP, service credentials, or API tokens.

The API generates the eight-digit OTP, persists only its keyed verifier, and binds the challenge to the worker, identity, Telegram-association row, and locality. Portal3 backend accepts the OTP once from the local API and sends it through the existing `TelegramService::sendMessage()` only after locking and rechecking the exact verified association. At confirmation the API again validates the account, identity, active worker, current locality, permission window, and the same Telegram association. Revocation or replacement between issue and confirmation therefore fails closed. Lost responses are retried only with the same idempotency key; API-side replay cannot create a second mark.

The API limits each active worker to five new capture operations per rolling hour and five disclosed OTP challenges per rolling hour, in addition to the existing per-operation maximum of five challenges, 30-second resend interval, three-minute OTP lifetime, and five verification attempts. The worker row lock serializes these checks across concurrent requests. Portal3 relays limit responses as HTTP 429 with a Spanish retry-later message.

## 4. Mark and processing semantics

API remains the only writer of the immutable raw mark. The event is sealed using the existing HMAC integrity service with server UTC time and server-controlled `PORTAL_TELEGRAM_VERIFIED` provenance. Device-origin fields remain null; no fictitious device or sequence is created. Source completeness remains `UNKNOWN`, which cannot support claims that the attendance window is complete. P1/P2 and Lector are unchanged; this feature does not classify a mark as entry or exit and does not declare a final attendance result.

## 5. Administration and schedules

The P25 Systems capability and authorization already granted are reused. The administrative list can show the full active RH roster to that specifically authorized principal; new authorization, linking, and scheduling still use effective permission, full configured-locality scope, canonical worker locality, and the existing M03/M04 services. Other positions do not inherit the P25 roster exception. Existing REMOTE-03/04 audit/history remains authoritative.

The administrator may link an existing active Portal3 account and configure an existing schedule or create a fixed station template through the existing template writer. No employee-account matching is inferred. A safe limited-account/invitation lifecycle does not exist in the inspected institutional account flow, so creating accounts for employees without an account is not included: no password is generated, no active account is created, and no role/module access is assigned by this feature.

## 6. Schema and activation

`migraciones/v2/2026_12_18_000001_create_portal_capture_remote.sql` is additive and required for operation/challenge/attempt/nonce/audit storage. It has not been installed by this implementation. Until this migration, the local API runtime flags, loopback service HMAC, OTP key ring, and Portal3 local capture flag/base URL are configured and verified, the UI remains unavailable for capture. No operational database writes or migrations were performed here.

No production activation, Plesk change, commit, push, or deployment is authorized by this addendum.
