# Zoom recording intake authentication and intake queue (#4541, #4597)

This is a candidate for staging. It does not change a Zoom subscription, a published n8n workflow, proxy routing, or a production credential.

The public Caddy routes for the `ZOOM` (primary recorded) and `Webhook` (secondary synchronous) recording inputs go to a private Node 24 relay. The relay verifies the [Zoom v0 HMAC](https://developers.zoom.us/docs/api/webhooks/#verify-webhook-events) over the raw request bytes using the Secret Token for that route, checks a five-minute timestamp window, and handles URL validation challenges locally using the key that verified the challenge. Invalid signatures return 403 without touching downstream processing. Unrelated authenticated events are acknowledged without forwarding. The protected public routes permit no unsigned exemptions under any circumstances.

## Route handling: primary asynchronous queue vs. secondary synchronous

- **Primary recording route (`ZOOM_INTAKE_PRIMARY_PATH`)**: The relay returns HTTP `204 No Content` to Zoom immediately after persisting the exact incoming body within a private SQLite WAL transaction operating in `synchronous = FULL`. Persistence occurs before the background worker initiates dispatch to the downstream Google Sheets workflow on private n8n.
  - A stable delivery identity is computed by hashing the combination of nonblank `account_id`, meeting `uuid`, and lexicographically sorted recording file IDs.
  - The same identity reuses its existing queue entry, even if the retry changes the file order or download URL. A different identity that overlaps any of the same account's recording file IDs returns HTTP `409 Conflict`; investigate the two file sets before replaying. Zoom does not retry a 409.
  - Malformed identities (missing mandatory nonblank `account_id`, `uuid`, or file IDs) return HTTP `400 Bad Request`.
  - Unavailable persistence, write lock failure, or storage exhaustion returns HTTP `503 Service Unavailable` so Zoom retries.
  - Each accepted primary payload receives a private trace identifier recorded in `x-systema-zoom-delivery-id`.
- **Secondary recording route (`ZOOM_INTAKE_SECONDARY_PATH`)**: Webhook forwarding remains completely synchronous and unchanged. Validated requests are proxied directly to the upstream private n8n handler.
- **Signed URL validation**: Challenge verification remains synchronous on both routes, answering within 3 seconds.

## Retry behavior, dispatch worker, and failure semantics

- **Zoom retry timestamp**: When Zoom issues a delayed retry, whether the request timestamp in `x-zm-request-timestamp` is refreshed or retains the original event time is explicitly **UNKNOWN**. Staging must run verification tests to determine real retry header characteristics.
- **Pending dispatches**: Unstarted pending records in SQLite are automatically redispatched upon relay restart.
- **Worker bounding**: The background dispatch worker is strictly bounded to 20 seconds per item. Container `stop_grace_period` is set to 25s in Compose to allow clean in-flight flush before SIGKILL.
- **Crash mid-dispatch**: A container crash or restart after dispatch has begun leaves the item in state `inflight`. It remains locked and waits for offline or operator reconciliation rather than double-submitting automatically.
- **HTTP status semantics**: Downstream HTTP `200` or `204` from n8n proves handoff only. Publication and any later retries are the workflow's responsibility. Other statuses, timeouts, and socket errors are ambiguous and put the record in `held`; only `ECONNREFUSED` before connecting is retried automatically.

## Reconciliation and operator CLI

Use the private `x-systema-zoom-delivery-id` to correlate an item to retained n8n execution history. Mark it `handed_off` only with positive evidence that n8n received it, and `not_started` only with positive evidence it did not. An absent log by itself is insufficient. Keep ambiguous items quarantined. Stop the relay and worker before resolving records.

Available CLI operations:
- `queue-status`: Show safe metadata for outstanding items and up to the 1,000 most recent completed handoffs, without payloads.
- `replay FILE`: Submit an exact recording payload file through the same durable queue. Use this for primary operator replays. Posting directly to the n8n loopback webhook bypasses the ledger; migrate existing primary replay scripts before rollout. The secondary operator path is unchanged.
- `resolve ID handed_off|not_started`: Reconcile an inflight or held item; only `not_started` queues it for dispatch again.

```bash
# Sandbox-only example; stop the service for resolve, not for queue-status or replay.
docker compose -f docker-compose.yml -f docs/n8n/zoom-intake.compose.yml.example stop zoom-intake
docker compose -f docker-compose.yml -f docs/n8n/zoom-intake.compose.yml.example run --rm --no-deps zoom-intake node /opt/zoom-intake/guard.mjs queue-status
docker compose -f docker-compose.yml -f docs/n8n/zoom-intake.compose.yml.example run --rm --no-deps zoom-intake node /opt/zoom-intake/guard.mjs resolve "$delivery_id" handed_off
docker compose -f docker-compose.yml -f docs/n8n/zoom-intake.compose.yml.example start zoom-intake
```

## Database protection, WAL state, and backups

- The database path inside the container is `/var/lib/zoom-intake/queue.sqlite`. The host directory `ZOOM_INTAKE_QUEUE_DIR` must pre-exist with ownership `1000:1000` and mode `0700`. Do not allow Compose to auto-create this path (`create_host_path: false`).
- Never perform a plain filesystem copy of a live `.sqlite` file and its `-wal`/`-shm` companions independently; doing so risks database corruption.
- Use a consistent SQLite backup (`VACUUM INTO` or the SQLite Online Backup API), or cleanly stop all queue users and verify the WAL is checkpointed before archiving the database.
- **Privacy notice**: Deleting or resolving rows in SQLite logically erases records, but raw payload blobs can remain retained in WAL journals, free pages, and historical backups until checkpointed and vacuumed. Secure backups and SQLite storage permissions accordingly.
- Retain tombstones for deduplication. Alert on elevated counts of `held` or `inflight` deliveries, oldest queue item age, and storage capacity limits.

## Staging and deployment gates

1. Identify each Zoom subscription and exact path. Account for the observed unsigned local submissions and known primary replay scripts before cutover. Zoom signatures do not bind a URL; separate route credentials and confirm subscriptions do not cause duplicate publication across the two routes.
2. Validate the [Caddy import](zoom-intake.Caddyfile.example) first in an ordered route on every public host that can reach n8n. Verify alternate hosts, relays, and normalized paths cannot bypass it. Keep the verifier private and the n8n host port on loopback. Confirm an unrelated webhook is unaffected.
3. In staging, verify real signed challenges and recordings, the required recording file IDs, and whether delayed retries refresh their signed timestamps. Measure edge acknowledgements on both routes under three seconds, even when the primary Sheets lookup is slow. Test hard crash, status reconciliation, primary operator replay, and downstream duplicate suppression with a disposable workflow. The queue deduplicates primary handoffs; it cannot guarantee a single publication inside n8n.
4. Store `ZOOM_INTAKE_PRIMARY_SECRETS` and `ZOOM_INTAKE_SECONDARY_SECRETS` in `/opt/n8n/zoom-intake.secrets.env` (mode `0600`). Use reviewed Node 24 image and module paths; never log bodies, signatures, or token values. Validate the Compose configuration without printing secrets.
5. Rehearse rollback in staging. Account for any accepted pending or ambiguous items and retain the ledger. Do not enable an unsigned public fallback. This change does not rotate the separate `oxalpha-ops` key in #4541.

Offline: run `node --test scripts/test_n8n_zoom_intake_guard.mjs scripts/test_n8n_zoom_recording_queue.mjs` with Node 24. These tests do not replace staging with real subscriptions.
