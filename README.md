# Componenta Mail

Transport-independent mail model and submission contract for PHP 8.5+. No mandatory third-party runtime dependency. No SMTP implementation, global configuration, queue or DI dependency.

```sh
composer require componenta/mail
```

```php
use Componenta\Mail\{Address, Attachment, Body, Message};
use Componenta\Mail\MailerInterface;

// $mailer is an implementation of MailerInterface supplied by the application.
$message = new Message(
    from: new Address('sales@example.org', 'Sales'),
    subject: 'Order confirmation',
    body: Body::html('<p>Thank you.</p>', text: 'Thank you.'),
    to: [new Address('customer@example.net')],
    attachments: [new Attachment('receipt.txt', 'Paid', 'text/plain')],
);
$result = $mailer->send($message);
```

## Contract

- Immutable messages, addresses, bodies, attachments, supplemental headers, envelopes and submission results. A mutable MessageBuilder is optional; build creates a snapshot.
- The model accepts a deliberately restricted mailbox syntax: unquoted dot-atom local parts (including UTF-8 without controls/separators) and DNS domains. It does not parse full RFC 5322 address lists, comments, quoted local parts or address literals. Domain names are lowercased; local part case is preserved. Unicode domains require optional ext-intl and UTS #46 non-transitional conversion. Without intl, callers can provide ASCII IDNA labels; ASCII labels are checked for DNS syntax, not decoded or DNS-verified. SMTPUTF8 is required for a non-ASCII local part; the adapter must check capability before submission.
- At least one of text/html is explicitly provided; empty strings are intentional. No MIME sniffing or automatic HTML-to-text conversion. Both are UTF-8, encoded and normalized on the wire by the adapter.
- Attachments store binary byte snapshots, not deferred paths or live streams. A Content-ID makes an attachment inline; inline parts require HTML. Supply a bare concrete media type (e.g. image/png), or determine it using an external MIME detector. Stream/file convenience methods require an explicit byte limit. Readable blocking streams are consumed from their current position, not rewound or closed by fromStream; caller configures timeouts and owns the stream. Invalid metadata is rejected before reading. Read failures (including I/O warnings and custom wrapper exceptions) use AttachmentReadException. I/O warnings are converted into sanitized exceptions rather than forwarded to the application's error handler; a warning followed by EOF does not count as a complete snapshot. The previous error handler is restored on every exit. The limit counts bytes returned by the stream; PHP may buffer underlying I/O. fromFile is for trusted local regular files only, not unsanitized paths. Reads in bounded chunks; there is no aggregate size or streaming-delivery guarantee; enforce application/transport limits separately. Do not pass secret or untrusted data into logs. There is no queue wire codec in this package; do not use PHP unserialize on untrusted payloads.
- Header names are case-insensitive. Supplemental X-*, List-* and selected common fields are supported as single-value strings. Structured values such as References or List-Unsubscribe must be supplied in their proper grammar by callers and handled by the adapter. Origin, destination, subject, date, message identity, MIME, routing and signing headers are controlled by the message or adapter. Single-line metadata rejects control characters; adapters are responsible for correct header encoding/folding and must never emit blind recipients in wire headers.
- The default envelope uses Sender (if supplied) or From and all To/Cc/Bcc recipients. An explicit envelope replaces these transport addresses without modifying headers. Message::requiresSmtpUtf8($envelope) checks visible header addresses plus the effective envelope; blind recipients excluded by the override do not force SMTPUTF8. Null envelope sender is the empty SMTP reverse path. Duplicate mailboxes across visible/blind recipient lists are rejected. The model requires at least one message recipient; an explicit envelope does not bypass that requirement.
- Accepted means the configured submission transport accepted responsibility, not delivered/read. TemporaryFailure and PermanentFailure mean definitely not accepted. Unknown means acceptance is indeterminate. SendResult always has exactly one outcome per effective envelope recipient, in envelope order. Do not automatically retry Accepted or Unknown. Retry only eligible TemporaryFailure recipients using a new envelope; the application is responsible for retry scheduling, idempotency and privacy. Transport exceptions implementing MailExceptionInterface are for failures known to precede any possible handoff. A failure after possible handoff must be represented by Unknown for affected recipients.
- An implementation must reject unsupported features before handoff instead of silently weakening semantics (including envelope overrides, SMTPUTF8, partial outcomes and attachments). Use UnsupportedFeatureException for unsupported capabilities. No adapter is bundled; an application must provide one. RecordingMailer is a test double, not a real transport.

## Development

```sh
composer install
composer check
# Dependency-free contract verification (also runs without Pest):
php tests/verify.php
```

The contract tests do not require network access. Real transport adapters need separate integration tests (MIME, SMTP, BCC confidentiality, partial acceptance, connection failures, TLS and SMTPUTF8).

Standards: RFC 5321/5322, RFC 2045–2049, RFC 2183, RFC 2392, RFC 6531/6532. This is a message model, not a complete RFC wire parser or encoder.

### Quality measurements

Run `composer mutate` with Xdebug coverage enabled, and `composer bench` without Xdebug. Mutation runs include all source classes rather than only covered lines; uncovered mutations are reported. Benchmarks report the median elapsed microseconds per operation over five samples and the largest incremental PHP-managed peak allocation, not RSS or a performance guarantee. The benchmark excludes transport and uses fixed in-memory inputs.

The mutation workflow enforces a minimum Pest score of 90% across the complete source set (`--everything`), including uncovered mutations. The threshold is not obtained by suppressing individual mutators. Inspect the raw tested, escaped, uncovered and timed-out counts as well as the reported score.

CI additionally requires at least 90% of all generated mutations to be reported as `tested`. Timeouts, uncovered and surviving mutations remain in the denominator and cannot inflate this stricter result. The independent summary checker fails closed on malformed or missing reports.
