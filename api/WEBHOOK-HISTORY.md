# Webhook delivery history and replay

Use `GET /v1/webhookDeliveries?filter=subscriptionId%20%3D%2012` to list attempts for subscription 12, newest first. Administrators can see only their own current subscriptions. Each result includes the attempt time, queue entry ID and HTTP status. A status of zero means the transport failed. The response omits payloads and receiver addresses.

Use the attempt ID in `POST /v1/webhookDeliveries/42:replay` with an empty body and the subscription's active key. The API checks current access to the event. A successful response means the worker will handle delivery. A replay keeps the original event ID, so receivers can detect duplicates.

For a failed delivery, only the latest pending attempt can be retried early. A finished or superseded failure returns HTTP 409. Replaying an accepted event queues it again and respects the subscription's backoff.

History is available for 24 hours. Cacti retains accepted event payloads for replay until cleanup. Failed events use the existing retry queue.
