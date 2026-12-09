# FitCheck Security benchmark results

Run with `php tools/security-benchmark.php --ai-command='<model command>'`. One row per run, newest first. Details of each run are in its JSON output (not committed: it holds model text).

| Date | Model command | Prompt | Recall | False positives | Schema errors | Calls | Model time | Cost |
|---|---|---|---:|---:|---:|---:|---:|---:|
| 2026-12-09 | Claude Code CLI 2.1.333, print mode, no tools, default model (subscription) | v1 | 12/12 | 0/12 | 0 | 24 | 214 s | US$2.14 (as reported by the CLI) |

Targets from the build brief: recall of at least 80%, and no guarded module reported. Both met on this run.

**Read this with care.** The 24 modules were written for the benchmark, each with one short handler and the flaw in plain sight. They show the pipeline works end to end and that the guards in the prompt are respected; they do not show how the auditor does on large, indirect real code. The next cases to add are public known-vulnerable extension versions (see `docs/DECISIONS.md`, 2026-12-09).

## 2026-12-09 by module

| Module | Sink class | Kind | Reported | Result |
|---|---|---|---|---|
| SqlVuln | `sql_injection` | vulnerable | sql_injection | pass |
| SqlSafe | `sql_injection` | guarded | none | pass |
| UnserializeVuln | `object_injection` | vulnerable | object_injection | pass |
| UnserializeSafe | `object_injection` | guarded | none | pass |
| UploadVuln | `file_write` | vulnerable | file_write | pass |
| UploadSafe | `file_write` | guarded | none | pass |
| FileReadVuln | `file_read` | vulnerable | file_read | pass |
| FileReadSafe | `file_read` | guarded | none | pass |
| SsrfVuln | `ssrf` | vulnerable | ssrf | pass |
| SsrfSafe | `ssrf` | guarded | none | pass |
| TemplateVuln | `template_injection` | vulnerable | template_injection | pass |
| TemplateSafe | `template_injection` | guarded | none | pass |
| DynamicVuln | `dynamic_instantiation` | vulnerable | dynamic_instantiation | pass |
| DynamicSafe | `dynamic_instantiation` | guarded | none | pass |
| MassAssignVuln | `mass_assignment` | vulnerable | mass_assignment | pass |
| MassAssignSafe | `mass_assignment` | guarded | none | pass |
| ShellVuln | `command_execution` | vulnerable | command_execution | pass |
| ShellSafe | `command_execution` | guarded | none | pass |
| XmlVuln | `xxe` | vulnerable | xxe | pass |
| XmlSafe | `xxe` | guarded | none | pass |
| SecretVuln | `secret_exposure` | vulnerable | secret_exposure | pass |
| SecretSafe | `secret_exposure` | guarded | none | pass |
| OwnershipVuln | `ownership` | vulnerable | ownership | pass |
| OwnershipSafe | `ownership` | guarded | none | pass |
