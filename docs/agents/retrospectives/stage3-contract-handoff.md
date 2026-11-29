# Stage 3 contract handoff retrospective

- Derive handoff requirement coverage and each scenario's exact worked-case links from the normative agreement, and probe removal of a required case. An unrelated existing case previously satisfied the validator.
- Guard every public OpenAPI path before checking methods, account for Path Item references, and follow request references when checking for internal clock inputs. Initial checks missed ADJ aliases and referenced inputs.
- Await a successful `npm ci --prefix frontend` in the verification worktree before starting `scripts/check-local.ps1`. A concurrent cold install left `tsc` unavailable on the first run.
