import { md, sanitizeHtml } from './markdown'

/** One top-level block of a reply: a paragraph, a list, a code block, … */
export interface LiveBlock {
  /** Its place in the reply; the same block keeps it while the text grows. */
  readonly id: number
  readonly html: string
  /** How much of the text it is. */
  readonly chars: number
}

interface Reference { href: string; title: string }
type References = Record<string, Reference | undefined>

interface Finished extends LiveBlock {
  readonly source: string
  /** Each link label it looked up, and what that led to then. */
  readonly labels: ReadonlyMap<string, string>
}

interface Top { token: number; start: number; end: number }

const meaning = (reference: Reference | undefined): string => reference === undefined ? '' : JSON.stringify([reference.href, reference.title])

/**
 * A reply that is still being written, as the HTML of its top-level blocks.
 *
 * Drawing the whole text again for every few words costs more the longer the
 * reply is, and replaces what the reader has selected or scrolled. So a block
 * that later text cannot change any more is parsed once and kept, and only the
 * end of the text is parsed again.
 *
 * The blocks together are always exactly what the text drawn in one go would
 * be. Two things reach back beyond the block being written:
 * - Its first line. In "1. a", blank line, "2" the "2" is a paragraph until
 *   the "." makes it the list's next item. So the last two blocks stay open.
 * - A link reference defined further down. A finished block remembers which
 *   labels it looked for and is drawn again when one of them gets a meaning.
 */
export class LiveMarkdown {
  /** Characters parsed so far: what the tests pin the cost with. */
  parsed = 0

  private finished: Finished[] = []
  private finishedSource = ''
  /** The references the finished blocks define. */
  private references: References = {}
  private seenReferences = ''
  private open: { raw: string; block: LiveBlock }[] = []

  constructor(private readonly sanitize: (html: string) => string = sanitizeHtml) {}

  update(text: string): LiveBlock[] {
    const source = text.replace(/\r\n?/g, '\n')
    // Another reply, or an edited one: nothing of the old text can be kept.
    if (!source.startsWith(this.finishedSource)) this.reset()

    const tail = source.slice(this.finishedSource.length)
    // What the tail defines lands on this object, what is defined above it shows through.
    const references = Object.create(this.references) as References
    const env = { references }
    const tokens = this.parse(tail, env)
    const tops: Top[] = []
    tokens.forEach((token, index) => {
      if (token.level === 0 && token.nesting >= 0 && token.map) tops.push({ token: index, start: token.map[0], end: token.map[1] })
    })

    const lines = lineStarts(tail)
    const at = (top: Top | undefined): number => top === undefined ? tail.length : lines[top.start] ?? tail.length
    const keep = settled(tops, tail, lines)
    for (let index = 0; index < keep; index++) this.finish(tail.slice(index === 0 ? 0 : at(tops[index]), at(tops[index + 1])))
    this.redefine(references)

    const first = this.finished.length
    const before = new Map(this.open.map((entry) => [entry.block.id, entry]))
    this.open = tops.slice(keep).map((top, index) => {
      const next = tops[keep + index + 1]
      const raw = md.renderer.render(tokens.slice(top.token, next?.token), md.options, env)
      const chars = at(next) - at(top)
      const id = first + index
      const old = before.get(id)
      return { raw, block: { id, chars, html: old?.raw === raw ? old.block.html : this.sanitize(raw) } }
    })

    return [...this.finished, ...this.open.map((entry) => entry.block)]
  }

  private reset(): void {
    this.finished = []
    this.finishedSource = ''
    this.references = {}
    this.seenReferences = ''
    this.open = []
  }

  private finish(source: string): void {
    const own = Object.create(this.references) as References
    this.finished.push(this.draw(this.finished.length, source, own))
    Object.assign(this.references, own)
    this.finishedSource += source
  }

  private draw(id: number, source: string, references: References): Finished {
    const looked = new Set<string>()
    const env = {
      references: new Proxy(references, {
        get: (target, label) => {
          if (typeof label !== 'string') return undefined
          looked.add(label)
          return target[label]
        },
      }),
    }
    const html = this.sanitize(md.renderer.render(this.parse(source, env), md.options, env))
    return { id, html, source, chars: source.length, labels: new Map([...looked].map((label) => [label, meaning(references[label])])) }
  }

  /** Draw the finished blocks again whose link labels mean something else in $references. */
  private redefine(references: References): void {
    const seen = JSON.stringify([this.finished.length, references])
    if (seen === this.seenReferences) return
    this.seenReferences = seen
    this.finished = this.finished.map((block) => {
      for (const [label, was] of block.labels) {
        if (meaning(references[label]) !== was) return this.draw(block.id, block.source, Object.create(references) as References)
      }
      return block
    })
  }

  private parse(source: string, env: object): ReturnType<typeof md.parse> {
    this.parsed += source.length
    return md.parse(source, env)
  }
}

/** How many of $tops no further text can change. */
function settled(tops: Top[], text: string, lines: number[]): number {
  for (let count = tops.length - 2; count > 0; count--) {
    const start = tops[count]?.start ?? 0
    // Straight below a link reference, the block may yet turn out to be its title.
    if ((tops[count - 1]?.end ?? 0) >= start || text.slice(lines[start - 1], lines[start]).trim() === '') return count
  }
  return 0
}

function lineStarts(text: string): number[] {
  const starts = [0]
  for (let at = text.indexOf('\n'); at !== -1; at = text.indexOf('\n', at + 1)) starts.push(at + 1)
  return starts
}
