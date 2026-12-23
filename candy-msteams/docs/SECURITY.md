# What access control protects, and what it doesn't

[Access control](ACCESS.md) decides who may use the bot, and which tools, files and commands it uses for each of them.
These are its limits. Know them before you write profiles.

## A room mixes trust

Everybody in a room writes into the same conversation, and the model reads all of it. Somebody with few rights
can write something there that is meant to act later, when somebody with more rights asks.

- The protection is that the bot asks before every change. It works only if people read what they approve.
- `rooms.modeCeiling` is `default` for this reason. Raise it only if everybody in all rooms has the same rights.
- Calls that only read don't ask. Planted text could make the bot look something up for a privileged person,
  and everybody in the room sees the answer.
- For work with many rights, use direct messages. `dmOnly: true` keeps a profile out of rooms.
- Everybody in a room can read all answers, also people whom the bot refuses.

## A shell is all or nothing

Whoever may use `Bash` can do everything that the bot's system user can do: read its passwords, change its
settings, give themselves every profile. The same goes for `PtyRun`, `ShellSend` and `Script`, and in practice for
`Write` and `Edit` without a path. Other limits in the same profile mean nothing then. Give these tools only to
people who could log in to that machine anyway.

## File tools need a path

`Read` alone includes the bot's own settings, and with them its passwords. Write `Read(/srv/work/**)`.

## Some tools reach other conversations

`Recall`, `SendMessage`, `Memory`, `Team`, `BoardPost` and `SkillWorkshop` read or write beyond the conversation they
are used in, and so does `@session:`. That can include somebody's direct messages. Keep them out of profiles for
people who shouldn't see that. `authorizer-check` warns about tools that make the other limits pointless.

## The bot has one identity

An API behind an MCP server sees the bot and not the person. A mistake in a profile is then a mistake with
everything the bot's credentials allow. Give the server the weakest credentials that work.

## The machine

- Run the bot as a system user of its own, not as a person's account.
- Whoever can change `config.json`, the authorizer's file or the file with the ties decides who may do what. Only
  the bot's user should be able to write them.
- Whoever sits at the bot's terminal, or uses its web page, is its owner and not held to any profile.

## A removal takes a moment

A yes is reused for `cacheSeconds`, 300 by default. What Teams says about a person is reused for up to a minute
on top. A running answer is checked at the same interval. What was done before stays done.

If somebody leaves, remove or change the address of their account too. Their first message ties a person to their
account, and an account nobody has used the bot with yet isn't tied.

## When something doesn't answer

If Teams or your directory doesn't answer, nobody is let in, and running answers stop at their next check. Your
directory being down therefore means the bot being down.

## What isn't checked

- The greeting when the bot is added to a conversation. It names no setting. If the bot doesn't serve that
  conversation, only the log says so.
- Texts that the bot's owner sends into a room (`notifyConversation`). In a direct message, the person is checked first.
- What somebody does with an answer they were allowed to get.
