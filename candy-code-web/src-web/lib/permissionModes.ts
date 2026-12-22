import type { PermissionMode } from '../protocol/generated'

/** Every permission mode, from the most careful to the least; the server refuses one it was not started for. */
export const PERMISSION_MODES: readonly PermissionMode[] = ['default', 'accept-edits', 'plan', 'auto', 'dont-ask', 'bypass-permissions']
