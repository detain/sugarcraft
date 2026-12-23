# Access control for chat users

By default everybody who may talk to a chat bot gets everything the bot can do. With access control, each
message is checked against your own user directory first:

1. The chat platform says who wrote the message (a user id and an email address).
2. An **authorizer** looks that person up and returns an account and its **grants**, such as `role:staff`.
3. **Profiles** in the bot's settings turn grants into rights: tools, chat commands, mode, approvals.

A person who isn't found, isn't allowed or matches no profile is refused. So is everybody while the
authorizer doesn't answer.

## Installing the programs

`authorizer-check` shows what the bot would let somebody do, and `authorizer-sql` looks people up in a database. Both
come with this package. They aren't in `candy-code.phar`, so there you install them beside it.

**Beside a phar**, with [Composer](https://getcomposer.org) in a directory of its own:

```sh
mkdir -p /srv/bot && cd /srv/bot
printf '{"minimum-stability": "dev", "prefer-stable": true}\n' > composer.json
composer require sugarcraft/sugar-plugins
```

The first line of `composer.json` is needed: the package has only development releases, and Composer refuses them
otherwise. The programs are then `/srv/bot/vendor/bin/authorizer-check` and `/srv/bot/vendor/bin/authorizer-sql`.
`composer update` in that directory brings them up to date; do that whenever you update candy-code.

**In a checkout of the monorepo**, the programs are `sugar-plugins/bin/authorizer-check` and
`sugar-plugins/bin/authorizer-sql`. They need the package's dependencies once:

```sh
cd sugar-plugins && composer install --no-dev
```

`authorizer-sql` also needs PHP's PDO driver for your database, such as `pdo_mysql`. To try out an authorizer of type
`http` with `authorizer-check`, add `composer require react/http`.

Whoever can write that directory decides who may do what, so nobody but its owner should be able to.

## Settings

In the bot's own settings file, `~/.candy-code/config.json`:

```json
{
  "channels.msteams": {
    "authorization": {
      "enabled": true,
      "authorizer": {
        "type": "command",
        "argv": ["/srv/bot/vendor/bin/authorizer-sql", "--config=/home/bot/.candy-code/authorization/directory.json"],
        "timeoutSeconds": 5
      },
      "identity": { "allowGuests": false, "emailDomains": ["example.com"] },
      "cacheSeconds": 300,
      "onRefused": "reply",
      "rooms": { "modeCeiling": "default" },
      "profiles": {
        "reader": { "tools": ["Read(/srv/work/**)", "mcp__tickets__get_*"] },
        "operator": {
          "tools": ["mcp__tickets__*"],
          "deny": ["mcp__tickets__delete_*"],
          "commands": ["new", "model"],
          "approve": "own"
        },
        "maintainer": { "tools": ["Bash"], "modeCeiling": "accept-edits", "approve": "any", "dmOnly": true }
      },
      "assign": [
        { "grant": "role:staff", "profile": "reader" },
        { "grant": "role:support", "profile": "operator" },
        { "grant": "perm:deploy", "profile": "maintainer" }
      ]
    }
  }
}
```

An unknown key, a wrong type or an unknown profile name is an error, and the channel doesn't start. The same
goes for a program that doesn't exist, and for a `--config` file that `authorizer-sql` would refuse. The
arguments of your own program aren't checked, so try it out with `authorizer-check` first.

The bot can't see a key that is written twice: the last one counts. `authorizer-check` reports it.

| Key | Default | Meaning |
|---|---|---|
| `enabled` | required | Whether people are checked at all |
| `authorizer` | required when enabled | See [Authorizers](#authorizers) |
| `identity.allowGuests` | `false` | Whether guest accounts of the chat platform are looked up. The bot then trusts the address that the platform shows for a guest, and another organization may have set it. `emailDomains` is no protection here, because it checks that same address. |
| `identity.emailDomains` | all | Only addresses in exactly these domains are looked up. A subdomain is another domain. |
| `cacheSeconds` | `300` | How long a yes is reused, at most a day. Somebody you remove keeps access this long. |
| `onRefused` | `reply` | `reply` or `silent` |
| `rooms.modeCeiling` | `default` | The most permissive mode in group chats and channels |
| `profiles` | required when enabled | Named sets of rights |
| `assign` | none | Which grant gives which profile. Grants are compared exactly. |
| `defaultProfile` | none | The profile of allowed people whose grants match nothing |

When enabled, there must be at least one `assign` entry or a `defaultProfile`.

A no is reused for 60 seconds. An error isn't reused: the next message asks again. Neither is a refusal because of
a [tie](#one-user-one-account), so a tie you remove no longer counts from the next message on.

### Profiles

A person gets every profile that one of their grants is assigned to.

| Field | Default | Several profiles together |
|---|---|---|
| `tools` | nothing | All of them. Patterns are those of `permissionRules`; MCP tools are `mcp__server__tool`. |
| `deny` | nothing | All of them, and a deny always wins |
| `modeCeiling` | `default` | The most permissive of `plan`, `default`, `accept-edits`, `auto`, but in rooms at most `rooms.modeCeiling` |
| `commands` | `help`, `whoami`, `status` | All of them, on top of the defaults. Exact names in lower case without the leading slash, such as `model`, `deploy/staging` or `reviewkit:review`. |
| `approve` | `none` | The highest of `none`, `own` (requests of their own turns) and `any` |
| `dmOnly` | `false` | Not combined. The profile doesn't count in rooms. |

Everybody may stop what runs for themselves. With `stop` in `commands`, a person may also stop what runs for
somebody else.

Whoever has a shell can do everything the bot's system user can, including reading its passwords and changing
these settings. Give `Bash`, `PtyRun`, `ShellSend` and `Script` only to people who could log in to that machine
anyway. File tools without a path have a similar effect, so give them one: `Read(/srv/work/**)`.

## One user, one account

The first time a person is let in, their chat user id is tied to the account that was found. Somebody without any
profile isn't let in and isn't tied. Later, a user id
that turns up with another account is refused, and so is an account that turns up with another user id. An
address that was given to a new employee therefore doesn't bring the old rights along.

This protects only accounts that are tied. Until then, an account is open to the first person who writes to the bot
with its address. So when somebody leaves, remove or change the address of their account in your directory too,
and don't leave that to the tie: they may never have used the bot.

After a legitimate change, remove the tie:

```sh
authorizer-check --channel=msteams --forget=<user id>
```

This counts at once; the bot doesn't need a restart. Ids that are GUIDs may be written in capitals or not.

The ties are kept in `msteams/account-pins.db` next to the settings file. The bot refuses to start when other
users can write that file or its directory.

## Trying it out

```sh
authorizer-check --channel=msteams --email=jane@example.com --user-id=<user id>
```

This runs the configured authorizer the way the bot does and prints the account, the grants, and the rights in
a direct message and in a room. It warns about tools that make the other limits pointless. It also works while
`enabled` is `false`, and it never ties or unties anybody. It reads the settings from `config.json` only, so
settings in other files don't show. The tenant id comes from the bot's `channels.json`; if there is none, give it
with `--tenant=<id>`, also for `--forget`. The exit status is 0 for allowed, 1 for refused and 2 if it couldn't be found out.

## Authorizers

| `type` | Options |
|---|---|
| `command` | `argv`: the program and its arguments; the program needs an absolute path. `timeoutSeconds`: default 5, at most 60. |
| `http` | `url`: `https`, or `http` on this machine. `tokenFile`: a private file whose content is sent as a bearer token. `timeoutSeconds`. Needs `react/http`. |
| `static` | `people`: a list of entries with `account`, `grants`, and `email` or `userId` or both, which then must both match. `label` is optional. For small teams and tests. |

### A database: `authorizer-sql`

Works with every PDO driver that has real prepared statements. Say your application has these tables:

```sql
CREATE TABLE users (id INTEGER PRIMARY KEY, email VARCHAR(255), full_name VARCHAR(100), status VARCHAR(20));
CREATE TABLE roles (id INTEGER PRIMARY KEY, name VARCHAR(50));
CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER);
```

Then `directory.json` is:

```json
{
  "dsn": "mysql:host=db.example.com;dbname=app;charset=utf8mb4",
  "username": "chatbot_ro",
  "passwordFile": "/home/bot/.candy-code/authorization/db.pass",
  "account": {
    "query": "SELECT id, email, full_name, status FROM users WHERE email = :email",
    "id": "id",
    "email": "email",
    "label": "full_name",
    "require": { "status": ["active"] }
  },
  "grants": [
    {
      "prefix": "role:",
      "query": "SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :account"
    }
  ]
}
```

- Give it a database user that can only read these tables.
- This file and the password file must belong to the bot's user, and nobody else may read them (mode `0600` or
  `0400`). Links are refused, and so is a key that is written twice.
- `:email` is lowercase. If your database compares case-sensitively, write `lower(email) = :email`.
- Exactly one row must match; two are a no. Don't add `LIMIT 1`, which would hide the second one.
- The address in the row is compared again, exactly except for upper and lower case, because many databases
  treat accented and plain letters as equal.
- `require` lists the accepted values of a column as text. A number is compared as its digits, true and false
  as `1` and `0`. `NULL` is never accepted.
- Each grant query returns one column. Every value becomes a grant with the prefix in front.

### Your own program

The program gets one JSON object on standard input:

```json
{"version": 1, "platform": "msteams", "tenantId": "t-1", "userId": "u-1", "email": "jane@example.com",
 "upn": "jane@example.com", "name": "Jane", "guest": false, "pinnedAccount": null}
```

It writes one JSON object to standard output and exits with status 0:

```json
{"version": 1, "allowed": true, "account": {"id": "42", "label": "Jane"}, "grants": ["role:support"]}
```

Or, for a no:

```json
{"version": 1, "allowed": false}
```

- Everything else is an error and refuses the person for now: another exit status, other keys, a key that is
  there twice, more than 64 KiB, or no answer in time.
- Build the answer with a JSON encoder, never by joining strings. A display name such as
  `x"},"account":{"id":"9` would otherwise write a part of your answer.
- Match on `email`, which is lowercase and plain ASCII, or on `userId`. Never match on `name`; everybody can
  choose their own. `upn` can be `null`.
- `pinnedAccount` is the account this user was tied to earlier, or `null`. You don't have to check it.
- `account.id` must stay the same for the same person.
- The program runs without a shell, in `/`, with only `PATH` and `LANG` set. It can't rely on other variables.
- When time is up, it is killed together with the processes it started. Those that leave its process group, with
  `setsid` or by becoming a daemon, are not reached and run on, so don't start any. On Windows, and with a PHP
  that lacks `posix` or `pcntl` on a system without `setsid`, only the program itself is killed.
- When the bot stops in an orderly way, running programs are killed too, and their lookups count as errors. For
  `candy-code serve` that includes Ctrl-C (`SIGINT`) and `SIGTERM`. A host of another kind that is ended by a signal
  must handle it and call `AuthorizationGate::close()` itself. `authorizer-check` ends its program on both signals.
- After `SIGKILL`, a signal that the host doesn't handle or a crash of PHP, the program runs on until it ends by
  itself, without a time limit. So give its slow parts, such as a database query, a limit of their own.
- What it writes to standard error is dropped, so keep a log of your own if you need one.

[examples/authorizer.py](examples/authorizer.py) is a complete one in Python.

### Your own web service

The `http` kind sends the same request as a `POST` with `Content-Type: application/json` and expects the same
answer with status 200. Redirects aren't followed; they are errors like every other status.
