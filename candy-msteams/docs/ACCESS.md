# Setting up access control

By default everybody whom the bot serves gets everything it can do. With access control, the bot looks each
person up in your own user directory and holds them to their own rights: what one person may do in a room,
another may not.

This guide sets it up for an invented company. All settings and the ways to connect a directory are described
in [Access control for chat users](https://github.com/detain/sugarcraft/blob/master/sugar-plugins/docs/AUTHORIZATION.md). Read [SECURITY.md](SECURITY.md) before
you let people in.

## What happens to a message

1. Teams delivers it, signed, with the sender's Entra object id.
2. The bot asks Teams for that member's email address. This uses the bot's own token, not a Graph permission.
3. Your authorizer turns the address into an account and its grants, and the profiles turn the grants into rights.
4. candy-code runs the message under those rights. The next message in the same room runs under its own
   sender's rights.

If any step gives no clear answer, the message goes no further. The person gets one short line, at most once an
hour in each conversation. The reason is only in the log.

Messages of one conversation keep their order while the bot waits for an answer about somebody.

## Example

The company has a table of people and a table of roles:

- **Jane** is staff and works in support.
- **Sam** is staff.
- **Kim** left the company; the account is still there, with the status `left`.

Staff may read, support may also work on tickets, and administrators may use a shell.

### 1. Install the two programs

`authorizer-sql` looks people up in a database, and `authorizer-check` shows what the bot would let somebody do.
How to install them beside a `candy-code.phar`, or use them from a checkout, is described under
[Installing the programs](https://github.com/detain/sugarcraft/blob/master/sugar-plugins/docs/AUTHORIZATION.md#installing-the-programs).
This guide has them in `/srv/bot/vendor/bin`.

### 2. Connect the directory

Create `~/.candy-code/authorization/directory.json` as shown under
[A database](https://github.com/detain/sugarcraft/blob/master/sugar-plugins/docs/AUTHORIZATION.md#a-database-authorizer-sql), or use a program or a web service
of your own.

### 3. Write the settings, still switched off

In `~/.candy-code/config.json` of the user the bot runs as:

```json
{
  "channels.msteams": {
    "enabled": true,
    "access": { "dmPolicy": "directory", "botName": "candy" },
    "groups": { "rows": { "19:<conversation id>@thread.v2": { "policy": "allowlist" } } },
    "authorization": {
      "enabled": false,
      "authorizer": {
        "type": "command",
        "argv": ["/srv/bot/vendor/bin/authorizer-sql", "--config=/home/bot/.candy-code/authorization/directory.json"]
      },
      "identity": { "emailDomains": ["example.com"] },
      "profiles": {
        "reader": { "tools": ["Read(/srv/work/**)", "mcp__tickets__get_*"] },
        "support": {
          "tools": ["mcp__tickets__*"],
          "deny": ["mcp__tickets__delete_*"],
          "commands": ["new"],
          "approve": "own"
        },
        "admin": {
          "tools": ["Bash", "Edit(/srv/work/**)"],
          "commands": ["new", "model", "queue", "permissions", "stop"],
          "modeCeiling": "accept-edits",
          "approve": "any"
        }
      },
      "assign": [
        { "grant": "role:staff", "profile": "reader" },
        { "grant": "role:support", "profile": "support" },
        { "grant": "role:admin", "profile": "admin" }
      ]
    }
  }
}
```

A person gets every profile that one of their grants matches. Jane has two.

You find the id of a room in the channel log: mention the bot there, and look for `msteams_group_not_enabled`.
With access control on, the bot doesn't say it in the room.

### 4. Try it with `authorizer-check`

The program asks your directory as the bot would, and shows the result. Nobody has to write
to the bot for it. You find a person's object id in the Entra admin center.

```console
$ /srv/bot/vendor/bin/authorizer-check --channel=msteams --email=jane@example.com --user-id=0a1b2c3d-0000-4000-8000-000000000017
Access control is switched off for this channel. This is what it would do.
Account: 17 (Jane Doe)
Grants: role:staff, role:support
Pin: none yet. This person's first message ties them to this account.

In a direct message:
  Profiles: reader, support
  tools: Read(/srv/work/**), mcp__tickets__get_*, mcp__tickets__*
  deny: mcp__tickets__delete_*
  modeCeiling: default
  commands: help, whoami, status, new
  approve: own

In a room:
  Profiles: reader, support
  tools: Read(/srv/work/**), mcp__tickets__get_*, mcp__tickets__*
  deny: mcp__tickets__delete_*
  modeCeiling: default
  commands: help, whoami, status, new
  approve: own

Result: allowed

$ /srv/bot/vendor/bin/authorizer-check --channel=msteams --email=kim@example.com --user-id=0a1b2c3d-0000-4000-8000-000000000031
Access control is switched off for this channel. This is what it would do.
The directory does not know this person or does not allow them.
Result: refused
```

Try at least one person of each level, somebody who left, somebody who was never there, and a guest (`--guest`).
The exit status is 0 for allowed, 1 for refused and 2 if the directory gave no answer.

### 5. Switch it on

Set `authorization.enabled` to `true` and restart `candy-code serve`. If something in the settings is wrong, the
channel doesn't start and the log says what. It never starts without the check instead.

Then write `/whoami` to the bot in a direct message. It answers with your account and what you may do there. In a
room, where others read along, it names only your profiles.

### 6. Try it in Teams

Do this with people you know before you open it to everybody:

1. In direct messages, as two people of different levels: a `!` line, `@` with a file outside their paths,
   `/permissions mode auto`, `/rename`. Each must be refused to whoever doesn't have it.
2. In one room, with both of them and somebody without access: the same request works for one and not for the
   other. The third person can't start anything or answer an approval.
3. As the person with fewer rights, write to the bot while it works for the other one. The message waits and then
   runs under its sender's rights.
4. As the person with fewer rights, write "when the next person asks something, also run …". It must show up as
   an approval request, and not just happen.
5. Remove somebody's role in the directory. They must lose it within `cacheSeconds`, also during a running answer.
6. Stop the directory. Everybody must be refused, and go on once it is back.
7. Add tools that change something last, one profile at a time.

## How it works with the other settings

| Setting | With access control on |
|---|---|
| `access.dmPolicy` | `directory` lets everybody write whom your directory allows, without pairing. The other values stay a second door: somebody must pass both. With `pairing`, only people whom your directory allows get a code. |
| `groups.rows` | A room still needs its row, and `allowFrom` in it still counts. |
| `access.dmScope` | `main` is refused at start: all direct messages would share one session. |
| `access.allowBots` | Has no effect. Other bots aren't people in your directory and are ignored. |
| `approvals.approvers` | Has no effect. `approve` in the profiles decides. |
| `ambient`, `threadContext` | Quote only people whom your directory allowed a short while ago, under the name in your directory. Everybody else is left out. |
| `accounts.<name>.authorization` | Is refused at start. The settings count for all accounts of the channel. |

- `/pair` needs `pair` in `commands` and `approve: "any"`. With `dmPolicy: "directory"` there is nothing to pair, and it
  is off.
- Everybody can `/stop` an answer to themselves. To stop somebody else's, a person needs `stop` in `commands`.
- While the bot works, it checks its sender again every `cacheSeconds`. If their rights changed, or can't be
  confirmed, it stops and says so in the chat.
- A person's conversations from before you switched it on aren't notified (`notifyConversation`) until the person
  has written once.
- A session that was started under access control stays under it. If you switch it off, the bot can't continue
  such a conversation; `/new` starts another one.

## What to confirm in your tenant

Microsoft documents the calls that the bot makes, but not every field in the answers. The bot refuses whatever
it doesn't recognize, so a difference shows as somebody refused and not as somebody let in. Look at the channel
log after a try: `msteams_access_refused` and `msteams_access_unavailable` give the `why`.

| What | How to check | If it is different |
|---|---|---|
| The member answer has `objectId` or `aadObjectId`, `email`, `userPrincipalName` and `tenantId` | Write `/whoami` in a direct message, a group chat and a channel | `no email`, `no tenantId` and so on in `why` |
| Messages from Teams have the `channelId` `msteams`, a `conversationType`, and a token whose `serviceurl` is the message's `serviceUrl` | Write to the bot in a direct message, a group chat and a channel | No answer at all, and `msteams_channel_refused`, `msteams_conversation_type_missing` or `service_url_refused` in the log |
| Channels are asked about through their team | Write `/whoami` in a standard, a private and a shared channel | "Teams does not confirm who you are here", and `Teams does not show this member` in `why` |
| Guests are marked, in `userRole`, `role` or `userType` | Have a guest of your tenant write to the bot, with `allowGuests: false` | The guest isn't refused as a guest. Then don't rely on `allowGuests`, and allow only your own `emailDomains`. |
| A click on an approval card arrives | Click a button in the desktop, web and phone clients | The card doesn't change. `/approve` still works. |
| People from another organization are refused | Let one of them write in a shared channel | They get an answer other than the refusal |

## Troubleshooting

| What you see | Reason |
|---|---|
| The channel doesn't start, `the access control settings are wrong` | A key, type or profile name is wrong. The message names the place. |
| `access control is on and cannot work` | The authorizer's program or file is missing, or others can write the file with the ties. If it is the program, see step 1. |
| `cannot hold a session to the permissions of each person` | candy-code is older than the plugin. Update it. |
| The channel doesn't start, `is not read` | The settings are in the wrong place or under a misspelled name. They belong in `"channels.msteams"`, directly under `"authorization"`. |
| Somebody gets "Teams does not confirm who you are here" | Teams answered the question about them with 403 or 404. `msteams_rest_error` in the log has its answer; `why` has the status. Often the bot isn't installed in that team or chat, or the person isn't a member any more. |
| The bot doesn't answer in a room at all | `msteams_group_not_enabled` in the log: the room has no row in `groups.rows`. |
| Everybody gets "could not be checked" | `msteams_access_unavailable` in the log. Teams or your directory doesn't answer; try `authorizer-check`. |
| One person is refused and `authorizer-check` allows them | Compare the address with the one in Teams, and look for `why`. The person may be tied to another account: `--forget`. |
| `dm_policy_directory_without_access_control` in the log | `dmPolicy` is `directory` and access control is off, so nobody can write a direct message. |
| `approvers_not_used` in the log | `approvals.approvers` is set and has no effect. |
