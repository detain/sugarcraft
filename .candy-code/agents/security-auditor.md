---
name: security-auditor
description: Reviews a diff or directory for OWASP-class issues; use before merging anything touching auth, input parsing, or SQL.
tools: [Read, Grep, Glob, Bash, Skill]
disallowedTools: [Write, Edit]
model: inherit
permissionMode: plan
maxTurns: 25
skills: [security-audit, php-best-practices]
mcpServers: [git]
memory: project
effort: high
isolation: worktree
color: red
---
