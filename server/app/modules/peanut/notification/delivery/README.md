# Optional notification delivery engine

## Workflow producer composition

`Contract\NotificationProducerRegistry` is bound by the selected Notification Provider.
It collects selected Module providers independently of Workflow;
their optional `notificationProducers(App)` method returns
`NotificationProducer` instances. Registration rejects duplicate keys. Each
producer fixes resource/operation/task/handler, authorizes publication and reads,
and resolves its own authorized event fact into template, frozen recipients, variables
and file keys. Do not bind a competing registry or accept caller-selected content.

For approval decisions, Workflow saves the event and calls
`WorkflowNotificationDelivery::deliverInbox` inside the command transaction.
The registered producer must be able to read its own event on that connection.
Notification reauthorizes, renders and writes one unread message per recipient,
deduplicated by tenant, publication identity and recipient. The event receipt
is `[]` (materialized with no jobs); SQL NULL means not materialized. Failure
rolls back the decision. No subsequent login session or worker is required.

Only messages with `inbox_delivered_at` are visible or mutable in the inbox.
The migration backfills delivered legacy inbox rows only. The old handler and
recovery path are for existing jobs, not new publications. Register external
channels in `Delivery/Task/ExternalChannels::DEFINITIONS` with a lowercase key
(`^[a-z][a-z0-9_]{0,15}$`, excluding `inbox`), a `notification.<key>` TaskHandler
and an attempt limit. Only external keys produce outbox records. The dispatcher
and worker use the same definitions; SMS still requires a verified recipient.

This producer path accepts exactly `['inbox']`. The generic template engine
supports inbox/SMS and rejects missing, extra or malformed template variables;
that does not turn the producer path into an SMS/Push API. The recipient resolver
is `TenantMemberRecipientResolver`; attachment bytes remain File-owned. Use the
[existing inbox runtime](../../../../../../web/src/modules/peanut-notification/README.md)
for presentation, filtering, revisions and identity disposal.

Channel administration uses `NoticeChannelService` and its
`ExternalTenantResolutionService` to resolve the tenant's configured binding.
This is separate from inbox-only producer delivery. The delivery engine binds
`UnavailableSmsRecipientResolver` and the LocalDev/Disabled provider described
below; no real SMS/Push adapter is demonstrated or added here.

Current production module providers do not register a concrete
`NotificationProducer`. The Workflow delivery consumer exists, but an actual
business event still requires its own selected authorized producer. An empty
registry is not evidence of a delivered Workflow notification.

## Errors and recovery

For legacy events only, failed materialization retains `NOTIFICATION_DELIVERY_PENDING`; diagnostics
reports the original event/outbox/Task state. Use only returned
`available_actions`: `retry_original` or `reauthorize`, with the original outbox
and expected job revision. Recovery rechecks source, tenant, Workflow diagnostics
and Task management access, records audit and uses its own idempotency key. Keep
exact key/input for an unknown attempt; do not republish a new Workflow decision.
Missing producers/templates/recipients and invalid contexts remain errors.
External channel delivery is NOT_RUN without real configuration and authorization.

This first-party implementation was moved from PHP Core into
`peanut.notification`. It supplies inbox/outbox, rendered template snapshot,
attachment reference, SMS provider, rate-limit, and task-handler behavior.

The current ModuleProvider binds the delivery repository, tenant-member recipient
resolver, optional File attachment resolver and official Task dispatcher/worker.
These source bindings do not prove that a particular instance has applied the
module migrations, enabled its producers or adopted the matching worker.

The provider explicitly chooses LocalDevSmsProvider only in the development
environment and DisabledSmsProvider otherwise; it does not authorize a real SMS
channel. Existing verification-code ledgers and failure limits remain separate.
Use the module's versioned migration and readiness checks before operation. Missing
schema, provider configuration or trusted execution context must not be replaced
by a second ledger or a successful-looking empty result.
