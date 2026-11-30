# Zoom recording intake authentication and intake queue (#4541, #4597)

This is a candidate for staging. It does not change a Zoom subscription, a published n8n workflow, proxy routing, or a production credential.

The public Caddy routes for the `ZOOM` (primary recorded) and `Webhook` (secondary recorded) inputs go to a private Node 24 relay. The relay verifies the [Zoom v0 HMAC](https://developers.zoom.us/docs/api/webhooks/#verify-webhook-events) over the raw request bytes using the independent Secret Token for that route, checks a five-minute timestamp window, and handles URL validation challenges locally using the key that verified the challenge. Invalid signatures return 403 without touching downstream processing. Unrelated authenticated events are acknowledged without forwarding. The protected public routes permit no unsigned exemptions under any circumstances.

## Route handling: primary and secondary asynchronous queues

Both routes are accepted asynchronously through their own instance of the existing queue module and background dispatch worker:

- **Primary recording route (`ZOOM_INTAKE_PRIMARY_PATH`)**: The relay returns HTTP `204 No Content` to Zoom immediately after persisting the exact incoming body to the primary SQLite DB (`ZOOM_INTAKE_QUEUE_PATH`, running in WAL mode with `synchronous = FULL`). Persistence occurs before the background worker initiates dispatch to downstream n8n.
- **Secondary recording route (`ZOOM_INTAKE_SECONDARY_PATH`)**: Handled identically and asynchronously through an isolated queue instance and worker backed by secondary SQLite DB located at the exact absolute path of `ZOOM_INTAKE_QUEUE_PATH` plus `.secondary` within the same private mount.
- **Delivery identity & deduplication**:
  - A stable delivery identity is computed per route by hashing the combination of nonblank `account_id`, meeting `uuid`, and lexicographically sorted recording file IDs.
  - The same identity reuses its existing queue entry on that route, even if a retry changes file order or download URLs. Overlapping file IDs under a different identity return HTTP `409 Conflict`; investigate the two file sets before replaying (Zoom does not retry 409).
  - Malformed identities (missing mandatory nonblank `account_id`, `uuid`, or file IDs) return HTTP `400 Bad Request`.
  - Unavailable persistence, write lock failure, or storage exhaustion returns HTTP `503 Service Unavailable` so Zoom retries.
  - Accepted payloads receive a private trace identifier in `x-systema-zoom-delivery-id`.
  - **No cross-route deduplication**: There is no cross-route deduplication. The exact same event delivered to both routes will dispatch to both once. Confirm staging subscription ownership before cutover.
- **Signed URL validation**: Challenge verification remains synchronous on both routes, answering within 3 seconds. Local persistence offers no latency guarantee during slow I/O; returning under 3 seconds is a staging acceptance requirement, not a system promise.

## Retry behavior, dispatch worker, and failure semantics

- **Zoom retry timestamp**: When Zoom issues a delayed retry, whether the request timestamp in `x-zm-request-timestamp` is refreshed or retains the original event time is explicitly **UNKNOWN**. Staging must run verification tests to determine real retry header characteristics.
- **Pending dispatches**: Unstarted pending records in SQLite are automatically redispatched upon relay restart.
- **Worker bounding**: Background dispatch workers are strictly bounded to 20 seconds per item. Container `stop_grace_period` remains 25s in Compose to allow clean in-flight flush before SIGKILL.
- **Crash mid-dispatch & failure handling**: Both routes handle holds, inflight evidence, and retries identically. A container crash or restart after dispatch has begun leaves the item in state `inflight`. It remains locked and waits for offline or operator reconciliation rather than double-submitting automatically.
- **HTTP status semantics**: Downstream HTTP `200` or `204` from n8n proves handoff only. Handoff is not publication; publication and downstream retries remain the workflow's responsibility. Other statuses, timeouts, and socket errors are ambiguous and mark the record `held`; only `ECONNREFUSED` before connecting is retried automatically.

## Reconciliation and operator CLI

Use `x-systema-zoom-delivery-id` to correlate an item to retained n8n execution history. Mark it `handed_off` only with positive evidence that n8n received it, and `not_started` only with positive evidence it did not. An absent log by itself is insufficient. Keep ambiguous items quarantined. Stop the relay and workers before resolving records.

The CLI defaults to the primary queue. Pass `--route secondary` before the command to operate on the secondary queue.

Available CLI operations:
- `[--route secondary] queue-status`: Show safe metadata for outstanding items and up to the 1,000 most recent completed handoffs, without payloads.
- `[--route secondary] replay FILE`: Submit an exact recording payload file through the durable queue for that route.
- `[--route secondary] resolve ID handed_off|not_started`: Reconcile an inflight or held item; only `not_started` queues it for dispatch again.

```bash
# Example queue-status and resolve (defaults to primary; prefix with --route secondary for secondary)
# Stop the service when resolving records.
docker compose stop zoom-intake

# Primary queue status & resolve
docker compose exec zoom-intake node /opt/zoom-intake/guard.mjs queue-status
docker compose exec zoom-intake node /opt/zoom-intake/guard.mjs resolve "$delivery_id" handed_off

# Secondary queue status & resolve
docker compose exec zoom-intake node /opt/zoom-intake/guard.mjs --route secondary queue-status
docker compose exec zoom-intake node /opt/zoom-intake/guard.mjs --route secondary resolve "$delivery_id" handed_off

docker compose start zoom-intake
```

*Note on existing direct loopback dispatcher bypass*: Posting directly to internal n8n loopback webhook endpoints bypasses the queue ledger on both routes. Migrate existing primary and secondary replay/direct scripts to the queue CLI prior to rollout.

## Database protection, WAL state, and backups

- No Compose changes: both databases reside on the same private mount. The container DB location follows `ZOOM_INTAKE_QUEUE_PATH` (primary) and `${ZOOM_INTAKE_QUEUE_PATH}.secondary` (secondary). Host directory permissions must be pre-set to ownership `1000:1000` and mode `0700` (`create_host_path: false`).
- Never perform a plain filesystem copy of a live `.sqlite` file and its `-wal`/`-shm` companions independently; doing so risks database corruption.
- Use a consistent SQLite backup (`VACUUM INTO` or the SQLite Online Backup API), or cleanly stop all queue users and verify WALs are checkpointed before archiving.
- **Privacy notice**: Deleting or resolving rows in SQLite logically erases records, but raw payload blobs can remain retained in WAL journals, free pages, and historical backups until checkpointed and vacuumed. Secure backups and storage permissions accordingly.
- Retain tombstones for deduplication. Alert on elevated counts of `held` or `inflight` deliveries, oldest queue item age, and storage capacity limits across both queues.

## Staging and deployment gates

1. Identify each Zoom subscription and exact path. Account for observed unsigned local submissions and migrate existing replay scripts on both routes. Zoom signatures do not bind URLs; maintain independent route keys and aliases to ensure full alias isolation, and confirm subscriptions do not double-dispatch across routes.
2. Validate the Caddy import first in an ordered route on every public host that can reach n8n. Verify alternate hosts, relays, and normalized paths cannot bypass it. Keep the verifier private and the n8n host port on loopback. Confirm unrelated webhooks are unaffected.
3. In staging, verify real signed challenges and recordings, required recording file IDs, and whether delayed retries refresh signed timestamps. Verify edge acknowledgements on both routes meet the staging acceptance requirement of under three seconds, even when downstream Sheets lookup is slow. Test hard crash, status reconciliation, replay operations, and downstream duplicate suppression with a disposable workflow. The queue deduplicates per-route handoffs; it cannot guarantee single publication inside n8n.
4. Store `ZOOM_INTAKE_PRIMARY_SECRETS` and `ZOOM_INTAKE_SECONDARY_SECRETS` in `/opt/n8n/zoom-intake.secrets.env` (mode `0600`). Never log bodies, signatures, or token values. Validate Compose configuration without printing secrets.
5. Rehearse rollback in staging. Account for accepted pending or ambiguous items and retain both ledgers. Never enable an unsigned public fallback. Keep API-key rotation (#4541 `oxalpha-ops`) strictly separate.

Offline: run `node --test scripts/test_n8n_zoom_intake_guard.mjs scripts/test_n8n_zoom_recording_queue.mjs` with Node 24. These tests do not replace staging with real subscriptions.
