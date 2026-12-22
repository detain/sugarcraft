import type { TranscriptItem } from '../stores/reducer'
import { t } from './i18n'

/** The bodies of $reply's fenced code blocks, in order; one left open runs to the end. */
export function codeBlocks(reply: string): string[] {
  const blocks: string[] = []
  let open: string[] | null = null
  let fence = 0
  for (const line of reply.split(/\r\n|\r|\n/)) {
    const run = /^`{3,}/.exec(line.trim())?.[0].length ?? 0
    if (open === null) {
      if (run > 0) {
        open = []
        fence = run
      }
    } else if (run >= fence && line.trim().length === run) {
      blocks.push(open.join('\n'))
      open = null
    } else {
      open.push(line)
    }
  }
  if (open !== null) blocks.push(open.join('\n'))
  return blocks
}

/**
 * What `/copy` means here: the last reply, or with a number that code block of
 * it counted from the end, as in the terminal. Throws the sentence that says
 * why there is nothing to copy.
 */
export function replyToCopy(items: readonly TranscriptItem[], which: string): string {
  let reply: string | null = null
  for (let i = items.length - 1; i >= 0 && reply === null; i--) {
    const item = items[i]
    if (item?.kind === 'assistant' && item.uiOnly !== true && item.content.trim() !== '') reply = item.content
  }
  if (reply === null) throw new Error(t('web.actions.copy_no_reply'))
  if (which === '') return reply
  const blocks = codeBlocks(reply)
  const block = /^[1-9]\d*$/.test(which) ? blocks[blocks.length - Number(which)] : undefined
  if (block === undefined) throw new Error(t('web.actions.copy_no_block', { which, count: blocks.length }))
  return block
}
