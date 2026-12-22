import type { CommandInfo } from '../stores/session'

/** A row's name without the slash some sources spell it with. */
export function commandName(command: CommandInfo): string {
  return command.name.replace(/^\//, '')
}

/** Whether a menu offers the row: it runs on the server, or this page does something for it. */
export function worksHere(command: CommandInfo): boolean {
  return command.runsIn === 'server' || command.source === 'file' || command.action !== undefined
}

/** Whether typing `/name` means this row: its name, or another spelling the server lists for it. */
export function answersTo(command: CommandInfo, name: string): boolean {
  return commandName(command) === name || (command.aliases ?? []).includes(name)
}

/** The row `/name` means. A row's own name wins over another row's alias, as on the server. */
export function findCommand(commands: readonly CommandInfo[], name: string): CommandInfo | undefined {
  return commands.find((command) => commandName(command) === name) ?? commands.find((command) => answersTo(command, name))
}

/** The rows a half-typed `/name` can still become, the one it already names first. */
export function commandsStartingWith(commands: readonly CommandInfo[], typed: string): CommandInfo[] {
  const prefix = typed.toLowerCase()
  const rows = commands.filter((command) =>
    [commandName(command), ...(command.aliases ?? [])].some((spelling) => spelling.toLowerCase().startsWith(prefix)))
  const named = findCommand(rows, typed)
  return named === undefined ? rows : [named, ...rows.filter((row) => row !== named)]
}
