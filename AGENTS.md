# AGENTS.md — `phramecms/logging`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://github.com/PhrameCMS/cms/blob/main/docs/agentic-workflow.md)
> Authoritative specification: [RFC 005: Structured Operational Logging & Diagnostics](https://github.com/PhrameCMS/cms/blob/main/docs/rfcs/005-logging.md)

## Module Purpose
`phramecms/logging` is the Wave-1 Structured Operational Logging & Diagnostics module for PhrameCMS:
- Monolog v3-backed `MonologChannelFactory` implementing `PhrameCms\Core\Contract\LoggerChannelFactoryInterface`
- Deterministic processor pipeline: `AmbientContextProcessor` -> pre-interpolation `SecretRedactionProcessor` -> `PsrLogMessageProcessor` -> custom `phrame.log_processor` -> final-stage `SecretRedactionProcessor`
- Canonical OTel-aligned JSONL (`CanonicalJsonLineFormatter`) and CRLF/ANSI-safe line formatting (`SafeLineFormatter`)
- Built-in fault-isolated sinks: `stderr`, daily rotating JSONL `file`, `syslog`, opt-in capped `db` ring-buffer (`phrame_log_entries` with ascending Monolog `level_rank`, re-entrancy guard & fallback circuit breaker), and optional `FingersCrossedHandler`
- `PhpErrorHandler` (PHP warnings, notices, deprecations, fatal shutdown errors) and optional `logging.settings` runtime tuning (`ConfigSchemaProviderInterface`)
- Queryable multi-surface diagnostics (`LogReaderInterface`, `JsonlFileLogReader`, `DatabaseLogReader`, `NullLogReader`, `log.list`, `log.prune`, CLI commands, MCP `phrame://logs/recent` resource, Admin UI `/admin/logs` + dashboard widget)

## Security & Protocol Invariants (Non-Negotiable)
- **Zero `stdout` writes**: `stdout` MUST be rejected by `LoggingConfig`; built-in console logging targets `php://stderr` exclusively so `bin/phrame-mcp` JSON-RPC framing and `bin/phrame --json` output are never corrupted.
- **Two-stage secret redaction**: `SecretRedactionProcessor` MUST run both **before** `PsrLogMessageProcessor` (preventing `{key}` interpolation of plaintext secrets into `message`) and **strictly last** before handlers (scrubbing custom `phrame.log_processor` additions).
- **Safe `file` & `JsonlFileLogReader` boundaries**: `PHRAME_LOG_DIR` MUST stay outside `public/`; `JsonlFileLogReader` MUST reject symlinks, validate filenames strictly against `/\Aphrame-\d{4}-\d{2}-\d{2}\.jsonl\z/`, and enforce bounded reverse-scan line caps (`20_000` lines).
- **Safe opt-in `db` sink**: Defaults to `warning`+ minimum level, enforces `max_rows` ring-buffer pruning, guards re-entrancy, and trips a per-request circuit breaker falling back to `stderr` on DB error.
- **Separate from `AuditLoggerInterface`**: NEVER replace, bypass, or mix operational logs into `phrame_audit_log`.
- **RBAC**: `log.list`, `phrame://logs/recent`, and `/admin/logs` MUST enforce `log.read`; `log.prune` MUST enforce `log.admin`; zero unauthenticated public REST log endpoints.

## Strict Boundaries (Non-Goals)
- Hard runtime dependencies are strictly `php`, `monolog/monolog`, `phramecms/core`, `psr/clock`, and `psr/log` (all sibling integrations — `database`, `config`, `routing`, `cli`, `mcp`, `admin`, `theme` — MUST be optional and guarded via `class_exists(...)` / `interface_exists(...)`).
- Do NOT bundle third-party SaaS observability SDKs (Sentry, Datadog, Loki, Slack); expose `phrame.log_handler` (`LogHandlerProviderInterface`) and `phrame.log_processor` (`LogProcessorProviderInterface`) instead.

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Logging\` -> `src/`, tests: `PhrameCms\Logging\Tests\` -> `tests/`.
- All tests MUST run in-process with zero external DB servers or live web servers.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open GitHub issue blockers.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
