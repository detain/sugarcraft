import type { MethodParams } from '../protocol/generated'

export type Reply = 'once' | 'always' | 'reject'
/** What an `always` to a policy question is given for. */
export type PolicyScope = 'file' | 'dir'

/** What goes with a verdict, as `permission.respond` takes it. */
export type AnswerOptions = Pick<MethodParams<'permission.respond'>, 'cascade' | 'note' | 'remember' | 'scope' | 'pattern'>

/**
 * Hands the question back to its card when the answer was refused; true when
 * the card itself says why, beside the field it is about.
 */
export type Refused = (failure?: unknown) => boolean

export function answerOptions(cascade: boolean, note: string, save = false, scope?: PolicyScope, pattern?: string): AnswerOptions {
  return {
    ...(cascade ? { cascade: true } : {}),
    ...(note !== '' ? { note } : {}),
    ...(save ? { remember: 'user' } : {}),
    ...(scope !== undefined ? { scope } : {}),
    ...(pattern !== undefined ? { pattern } : {}),
  }
}
