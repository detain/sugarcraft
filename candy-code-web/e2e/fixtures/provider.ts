import { mkdirSync, writeFileSync } from 'node:fs'
import { createServer } from 'node:http'
import type { AddressInfo } from 'node:net'
import { join } from 'node:path'

/**
 * A model of this machine for the specs that need an agent, which the offline
 * EchoProvider cannot be: an OpenAI-compatible endpoint on the loopback whose
 * answer follows from the prompt. `ASKS <word>` makes it call Bash with
 * `echo <word>` and end with its result, `FAILS` is refused, anything else is
 * answered at once.
 */
export interface StubProvider {
  /** The prompts it was asked, oldest first. */
  readonly prompts: string[]
  /** Make it the provider of the server that starts on $scratch, whose saved workflows are $workflows, YAML by name. */
  configure(scratch: string, workflows?: Record<string, string>): void
  close(): Promise<void>
}

interface Row {
  role: string
  content?: unknown
}

const textOf = (content: unknown): string => (typeof content === 'string' ? content : JSON.stringify(content ?? ''))

export function startStubProvider(): Promise<StubProvider> {
  const prompts: string[] = []
  let calls = 0
  const server = createServer((request, response) => {
    let raw = ''
    request.on('data', (chunk: Buffer) => { raw += chunk.toString('utf8') })
    request.on('end', () => {
      if (request.method !== 'POST' || !(request.url ?? '').endsWith('/chat/completions')) {
        response.writeHead(404).end()
        return
      }
      const { messages, stream } = JSON.parse(raw) as { messages: Row[]; stream?: boolean }
      const answered = messages.some((row) => row.role === 'tool')
      // The rows the harness adds after what was asked are no prompt.
      const prompt = messages.filter((row) => row.role === 'user').map((row) => textOf(row.content)).filter((text) => !text.startsWith('<')).at(-1) ?? ''
      if (!answered) prompts.push(prompt)
      if (prompt.includes('FAILS')) {
        response.writeHead(400, { 'content-type': 'application/json' }).end('{"error":{"message":"the stub refuses this prompt"}}')
        return
      }
      const asks = answered ? null : /ASKS (\w+)/.exec(prompt)
      const message = asks === null
        ? { role: 'assistant', content: 'The stub is done.' }
        : {
            role: 'assistant',
            tool_calls: [{ index: 0, id: `call_${++calls}`, type: 'function', function: { name: 'Bash', arguments: JSON.stringify({ command: `echo ${asks[1]}` }) } }],
          }
      const finish = asks === null ? 'stop' : 'tool_calls'
      if (stream !== true) {
        response.setHeader('content-type', 'application/json')
        response.end(JSON.stringify({ choices: [{ index: 0, message, finish_reason: finish }], usage: { prompt_tokens: 1, completion_tokens: 1 } }))
        return
      }
      response.setHeader('content-type', 'text/event-stream')
      response.write(`data: ${JSON.stringify({ choices: [{ index: 0, delta: message, finish_reason: null }] })}\n\n`)
      response.write(`data: ${JSON.stringify({ choices: [{ index: 0, delta: {}, finish_reason: finish }] })}\n\n`)
      response.end('data: [DONE]\n\n')
    })
  })

  return new Promise((started) => {
    server.listen(0, '127.0.0.1', () => {
      const { port } = server.address() as AddressInfo
      started({
        prompts,
        configure(scratch, workflows = {}) {
          const config = join(scratch, 'home', '.candy-code')
          writeFileSync(join(config, 'config.json'), JSON.stringify({
            provider: 'stub',
            providers: { stub: { type: 'custom', name: 'stub', baseUrl: `http://127.0.0.1:${port}/v1`, model: 'stub-model' } },
          }), { mode: 0o600 })
          mkdirSync(join(config, 'workflows'))
          for (const [name, yaml] of Object.entries(workflows)) writeFileSync(join(config, 'workflows', `${name}.yaml`), yaml)
        },
        close: () => new Promise<void>((closed) => {
          server.closeAllConnections()
          server.close(() => closed())
        }),
      })
    })
  })
}
