/** The glyph of a workflow stage or step, in the vocabulary of the runs' tree. */
export function stepIcon(status: string): string {
  switch (status) {
    case 'running':
    case 'started':
      return '●'
    case 'completed':
      return '✔'
    case 'failed':
    case 'timed_out':
      return '✖'
    case 'stopped':
    case 'interrupted':
      return '■'
    default:
      return '◌'
  }
}
