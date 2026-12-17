---
name: reviewer
description: Reviews code for quality, security, and consistency; use before committing or opening a PR on anything non-trivial.
tools: [Read, Grep, Glob, Bash, Skill]
disallowedTools: [Write, Edit]
model: inherit
permissionMode: plan
maxTurns: 30
skills: [code-review, php-best-practices, security-audit]
mcpServers: [git]
memory: project
effort: high
background: true
isolation: worktree
color: green
---
