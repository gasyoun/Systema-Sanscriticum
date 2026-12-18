# ADR 0018: Hold a recording when its course is ambiguous

_Created: 29-11-2026 · Last updated: 29-11-2026_

**Status:** Accepted in the 29 November 2026 design review; implementation pending.

On 27 November, two courses shared a Zoom meeting ID and a Telegram chat. The
workflow selected a stale spreadsheet row and published the lesson into course
447 instead of 448. The lesson was added to 448 using the existing upload. The
underlying ambiguity remained open in [Systema #4582](https://github.com/gasyoun/Systema-Sanscriticum/issues/4582).

A recording with one verified course proceeds. If multiple courses remain
plausible, hold the recording, alert the operator, and keep it retryable. Once
the mapping is corrected, replay may deliver it to the verified course. A hold
must neither upload nor publish, and replay after a completed delivery must not
create a duplicate. The operator must be able to distinguish a held recording
from a delivered one.

This permits intentional reuse of Zoom IDs. Requiring globally unique meeting
IDs would rule out legitimate reuse; choosing the newest row still permits
misdelivery. A hold can delay delivery until an operator fixes the mapping.

The first implementation slice covers this routing rule. The admin pagination
fix follows in its own change. Then review Zoom intake and credential handling,
followed by paid access and cold restore evidence. Work proceeds one slice at a
time. This decision does not set a new paid-access policy or authorize a live
workflow change.
