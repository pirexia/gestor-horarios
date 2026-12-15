// REQ-CORE-955 (OpenSSF Scorecard); spec 0.12 §6.9, §6.12 y §8; DEC-166; INV-015.
// Pruebas de CONTENIDO de .github/workflows/scorecard.yml: cada regla tiene su sabotaje que la deja en rojo con un mensaje concreto.
//
// QUEDA PARA EL PRIMER PUSH A develop, que estas pruebas NO sustituyen (analizan el fichero, no ejecutan GitHub):
//   - REQ-CORE-955 (C): que la acción publique resultados, que el SARIF aparezca en code scanning y que el primer schedule corra.
//   - Que el workflow NO sea un check requerido (ajuste de protección de ramas del repositorio, no verificable desde un fichero).
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
// @ts-expect-error script .mjs sin tipos
import { checkRepository, checkWorkflow } from './check-scorecard.mjs'
// @ts-expect-error script .mjs sin tipos
import { parseYaml } from './mini-yaml.mjs'

const REPO = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
const RAW = readFileSync(join(REPO, '.github', 'workflows', 'scorecard.yml'), 'utf8')
const check = (raw: string): string[] => checkWorkflow(parseYaml(raw), raw)

function sabotage(raw: string, from: string | RegExp, to: string): string {
  const out = raw.replace(from, to)
  expect(out, `el sabotaje no cambió nada: ${String(from)}`).not.toBe(raw)
  return out
}
const expectRed = (raw: string, fragment: string) => {
  const errors = check(raw)
  expect(errors.some((e) => e.includes(fragment)), `se esperaba «${fragment}» en:\n${errors.join('\n') || '(sin errores)'}`).toBe(true)
}

describe('REQ-CORE-955 · scorecard.yml (spec 0.12 §6.9)', () => {
  it('REQ-CORE-955 · el estado real del repositorio cumple todas las reglas', () => {
    expect(checkRepository()).toEqual([])
  })

  it('REQ-CORE-955 · el SHA de la acción es el de v2.6.0 y está registrado como excepción justificada (DEC-166)', () => {
    expect(RAW).toContain('ossf/scorecard-action@23f22cd43608bae7a1f1fa2603d7314dee9538a5 # v2.6.0')
    expect(RAW).toContain('DEC-166')
  })

  it('REQ-CORE-955 · control positivo: una acción sin SHA (etiqueta) falla', () => {
    expectRed(sabotage(RAW, /ossf\/scorecard-action@[0-9a-f]{40}/, 'ossf/scorecard-action@v2.6.0'), 'no está fijada por SHA')
  })

  it('REQ-CORE-955 · control positivo: un SHA de 39 hex falla', () => {
    expectRed(sabotage(RAW, /(github\/codeql-action\/upload-sarif@[0-9a-f]{39})[0-9a-f]/, '$1'), 'no está fijada por SHA')
  })

  it('REQ-CORE-955 · control positivo: una acción de terceros no admitida falla', () => {
    expectRed(sabotage(RAW, 'actions/checkout@', 'actions/cache@'), 'acción no admitida')
  })

  it('REQ-CORE-955 · control positivo: permisos de más en el job fallan', () => {
    expectRed(sabotage(RAW, '      id-token: write\n', '      id-token: write\n      packages: write\n'), 'permiso de más')
  })

  it('REQ-CORE-955 · control positivo: permisos de escritura a nivel raíz fallan', () => {
    expectRed(sabotage(RAW, /^permissions:\n {2}contents: read/m, 'permissions:\n  contents: read\n  security-events: write'), 'nivel raíz')
  })

  it('REQ-CORE-955 · control positivo: sin id-token: write en el job falla', () => {
    expectRed(sabotage(RAW, '      id-token: write\n', ''), 'falta el permiso id-token')
  })

  it('REQ-CORE-955 · control positivo: pull_request_target falla', () => {
    expectRed(sabotage(RAW, 'on:\n  push:', 'on:\n  pull_request_target:\n  push:'), 'pull_request_target')
  })

  it('REQ-CORE-955 · control positivo: pull_request (publicar fuera de la rama por defecto) falla', () => {
    expectRed(sabotage(RAW, 'on:\n  push:', 'on:\n  pull_request:\n  push:'), 'disparador no admitido')
  })

  it('REQ-CORE-955 · control positivo: push a otra rama que no es la por defecto falla', () => {
    expectRed(sabotage(RAW, 'branches: [develop]', 'branches: [develop, staging]'), 'rama por defecto')
  })

  it('REQ-CORE-955 · control positivo: sin cron semanal falla', () => {
    expectRed(sabotage(RAW, /schedule:\n {4}- cron: "[^"]+"\n/, ''), 'disparador semanal')
  })

  it('REQ-CORE-955 · control positivo: sin subida SARIF a code scanning falla', () => {
    expectRed(sabotage(RAW, /upload-sarif@/, 'upload-artifact@'), 'falta la subida SARIF')
  })

  it('REQ-CORE-955 · control positivo: publish_results distinto de true falla', () => {
    expectRed(sabotage(RAW, /^( +)publish_results: true/m, '$1publish_results: false'), 'publish_results')
  })

  it('REQ-CORE-955 · control positivo: checkout con credenciales persistentes falla', () => {
    expectRed(sabotage(RAW, /persist-credentials: false/, 'persist-credentials: true'), 'persist-credentials')
  })

  it('REQ-CORE-955 · control positivo: un paso run falla', () => {
    expectRed(sabotage(RAW, /(    steps:\n)/, '$1      - run: echo hola\n'), 'pasos run no admitidos')
  })
})
