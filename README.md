# `phramecms/logging`

Structured Monolog v3-backed operational logging, secret redaction, fault-isolated sinks (`stderr`, rotating JSONL `file`, `syslog`, opt-in capped `db` ring-buffer, optional `fingers_crossed`), and queryable multi-surface diagnostics (`log.list`, CLI, MCP, Admin UI) for [PhrameCMS](https://github.com/PhrameCMS).

See [RFC 005: Structured Operational Logging & Diagnostics](https://github.com/PhrameCMS/cms/blob/main/docs/rfcs/005-logging.md) for the full architectural specification.

## Verification

```bash
composer check
```
