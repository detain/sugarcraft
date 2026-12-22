import { existsSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { generate, toType } from '../../../scripts/gen-protocol.mjs'
import { EVENT_KINDS, IDEMPOTENT_METHODS, METHOD_SCOPES, PROTOCOL } from '../generated'

// vitest runs from the package root.
const schemaPath = resolve(process.cwd(), '../candy-code/docs/protocol/candy-code.v1.schema.json')
const generatedPath = resolve(process.cwd(), 'src-web/protocol/generated.ts')

// A committed miniature of the schema (candy-code-web-STEP-25): the fixture
// leg below always has its tie-back target, so a split-repo clone gets the
// guard instead of a vanishing skip. Its expected output beside it is the
// generator's own bytes for that fixture — when scripts/gen-protocol.mjs
// changes output shape, regenerate it by calling generate() on this schema
// and writing the result over fixtures/generated.expected.ts.
const fixtureSchemaPath = resolve(process.cwd(), 'src-web/protocol/__tests__/fixtures/candy-code.v1.schema.json')
const fixtureExpectedPath = resolve(process.cwd(), 'src-web/protocol/__tests__/fixtures/generated.expected.ts')

describe('gen:protocol', () => {
  it('generated.ts matches the server schema (run `npm run gen:protocol`)', () => {
    if (!existsSync(schemaPath)) {
      // Out-of-tree there is no sibling schema to tie back against — but the
      // absence must be loud, not laundered into a skip (the old
      // `it.skipIf(!existsSync(...))` let a moved or deleted schema pass as
      // "not applicable"). The fixture leg below still guards the generator
      // standalone, so opting out of this leg is an explicit, named call.
      if (process.env.CANDY_CODE_WEB_NO_SCHEMA_TIEBACK) return
      throw new Error(
        `no protocol schema at ${schemaPath} — run inside the sugarcraft monorepo, ` +
          'or set CANDY_CODE_WEB_NO_SCHEMA_TIEBACK=1 to opt out of this leg ' +
          '(the bundled-fixture leg still ties the generator back standalone)',
      )
    }
    const schema = JSON.parse(readFileSync(schemaPath, 'utf8'))
    const fresh = generate(schema, 'candy-code/docs/protocol/candy-code.v1.schema.json')
    expect(readFileSync(generatedPath, 'utf8')).toBe(fresh)
  })

  it('the generator ties the bundled fixture back to its committed output', () => {
    const schema = JSON.parse(readFileSync(fixtureSchemaPath, 'utf8'))
    const fresh = generate(schema, 'candy-code/docs/protocol/candy-code.v1.schema.json')
    expect(readFileSync(fixtureExpectedPath, 'utf8')).toBe(fresh)
  })

  it('maps the JSON Schema subset the protocol uses', () => {
    expect(toType({ type: 'string' })).toBe('string')
    expect(toType({ type: ['integer', 'null'] })).toBe('number | null')
    expect(toType({ enum: ['a', 'b'] })).toBe('"a" | "b"')
    expect(toType({ $ref: '#/$defs/SessionId' })).toBe('SessionId')
    expect(toType({ oneOf: [{ $ref: '#/$defs/Usage' }, { type: 'null' }] })).toBe('Usage | null')
    expect(toType({ type: 'array', items: { enum: ['x', 'y'] } })).toBe('("x" | "y")[]')
    expect(toType({ type: 'object', additionalProperties: { type: 'string' } })).toBe('Record<string, string>')
    expect(toType({})).toBe('unknown')
    expect(toType({ type: 'object', properties: { a: { type: 'string' }, 'b.c': { type: 'boolean' } }, required: ['a'] }))
      .toBe('{\n  a: string\n  "b.c"?: boolean\n}')
  })

  it('carries the protocol tables', () => {
    expect(PROTOCOL).toBe(1)
    expect(METHOD_SCOPES['permission.respond']).toBe('approve')
    expect(METHOD_SCOPES['session.list']).toBe('read')
    expect(IDEMPOTENT_METHODS).toContain('session.send')
    // A message, a pause or a new schedule whose answer got lost is sent again and done once.
    for (const method of ['agents.message', 'agents.control', 'workflow.message', 'workflow.pause', 'schedules.set', 'bg.spawn'] as const) expect(IDEMPOTENT_METHODS).toContain(method)
    expect(IDEMPOTENT_METHODS).not.toContain('session.subscribe')
    // SES-3: the share-page methods ride the schema into the client tables.
    expect(METHOD_SCOPES['session.share']).toBe('write')
    expect(METHOD_SCOPES['session.shares']).toBe('read')
    expect(METHOD_SCOPES['session.unshare']).toBe('write')
    // C-SES-7.e: import and the archive tray pair ride the same tables, and
    // all three are side-effecting — replay-safe by the digest-keyed ledger
    // (import) and the WHERE-clause idempotence (archive/unarchive).
    expect(METHOD_SCOPES['session.import']).toBe('write')
    expect(METHOD_SCOPES['session.archive']).toBe('write')
    expect(METHOD_SCOPES['session.unarchive']).toBe('write')
    expect(IDEMPOTENT_METHODS).toContain('session.import')
    expect(IDEMPOTENT_METHODS).toContain('session.archive')
    expect(IDEMPOTENT_METHODS).toContain('session.unarchive')
    // C-SES-8.a: usage.rollup rides the same tables — a read, with no write
    // path on the wire (the Usage panel renders the fold and links Settings).
    expect(METHOD_SCOPES['usage.rollup']).toBe('read')
    expect(EVENT_KINDS['assistant.delta']).toEqual({ durable: false, scope: 'session' })
    expect(EVENT_KINDS['tool.finished']).toEqual({ durable: true, scope: 'session' })
  })
})
