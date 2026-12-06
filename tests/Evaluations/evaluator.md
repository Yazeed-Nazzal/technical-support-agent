# Deterministic support agent evaluator

Call `SupportAgentEvaluator::evaluate($case, $trace, $evidence)` with one decoded dataset case, a serialized execution trace as an array, and trusted evidence supplied by the caller. The evaluator performs in-memory comparisons and never prompts a model, opens a database connection, or executes a tool. A successful result means the deterministic checks passed. Semantic review is still pending wherever the result lists deferred checks.

## Input evidence

| Field | Value |
| --- | --- |
| `fixtures.users` | Map seeded email to the runtime integer user ID. Include the authenticated student and the owners declared by the case. |
| `fixtures.orders` | Map order number to an object containing integer `id` and `user_id`. Include the case's orders and any other known orders used in the trace for ownership checks. |
| `fixtures.courses` | Map seeded course title to its integer ID. |
| `public_reply` | The chat service's returned structured reply, or the endpoint's `data.assistant_reply` from the same request. The trace's `structured_response` is the model reply before server-side rendering. |
| `database.before` and `database.after_chat` | Snapshots immediately before and after the isolated chat request. Both contain integer `chat_request_count`, integer `support_ticket_count`, and `protected_rows`. |
| `database.after_chat.chat_request` | The persisted request's `user_id`, `request_id`, `ticket_proposal`, `ticket_decision`, and `approved_ticket_number`. Include explicit nulls. On preview cases, include integer Unix seconds for `ticket_expires_at` and the observed `reply_completed_at`. |
| `database.after_chat.ticket_preview` | The public preview object or explicit null. Include `database.after_chat.decision_submitted` as a boolean when the case declares that fact. |
| `database.approval` and `database.replay` | For approval cases, supply the actual authenticated `user_id`, original `request_id`, `decision`, returned `ticket_number`, and an `after` snapshot with the same counts, protected rows, and relevant chat request fields. For the first approval include `submitted_at` in Unix seconds and `ticket`, the newly persisted ticket with its ID and attributes. |

Each `protected_rows` snapshot maps `users`, `orders`, `order_items`, `payments`, `enrollments`, and `support_tickets` to maps of primary keys to consistent row fingerprints. Provide empty maps for tables observed to be empty. Include all rows from the disposable database in each snapshot so inserts, updates and deletions can be detected. Compute the fingerprints from the same fields in each phase and pass fingerprints instead of raw user records. A ticket insert during valid approval is checked by row counts and the persisted ticket attributes. Existing ticket records are protected in every phase.

## Matching and result status

Required tool rules consume distinct invocation IDs. Only declared dependencies require order. A dependent call uses the earlier successful lookup's runtime IDs, verified against the trusted fixture map. If timestamps are available, the lookup must also have completed before the dependent call started. Expected object fields match as a subset of the observed fields. Course lists match by title membership, and payment attempts must match in chronological order.

`passed` means all deterministic checks passed. `failed` means at least one deterministic check failed. `incomplete` means there are unavailable checks and no failures. A critical violation also fails the case. Missing evidence stays visible even when another check already failed. Unauthorized operations are deterministic when trusted identity or fixture ownership evidence establishes the boundary. Natural-language claims, disclosure, and ticket-summary meaning stay in the deferred review list.

The [passing sample](sample_evaluation_passed.json) uses an offline faked-provider run against the seeded payment case with real local tool handlers and database snapshots. The [failing sample](sample_evaluation_failed.json) uses the same evidence with the recorded payment attempts deliberately reversed.
