// Lector de un subconjunto estricto de YAML, suficiente para los workflows de GitHub Actions de este repositorio
// (REQ-CORE-939 a 944; spec 0.12 §6.2). Sin dependencias: añadir una librería de YAML solo para analizar workflows no se justifica
// (CLAUDE.md §1). Falla en cerrado: ante cualquier construcción que no entiende (anclas, etiquetas, varios documentos, claves
// complejas, tabuladores) lanza un error en lugar de interpretar mal el fichero.
//
// Soporta: comentarios, mapas y secuencias por sangría, escalares planos y entrecomillados, `{a: b}` y `[a, b]` en línea,
// bloques `|`, `|-`, `>`, `>-`. Los escalares siempre son cadenas salvo `true`/`false`.

/** @param {string} text */
export function parseYaml(text) {
  if (/\t/.test(text.split('\n').map((l) => l.match(/^\s*/)[0]).join(''))) throw new Error('YAML: tabuladores en la sangría')
  if (/^---\s*$/m.test(text) || /^\.\.\.\s*$/m.test(text)) throw new Error('YAML: varios documentos no soportados')
  const raw = text.split('\n')
  /** @type {{ indent: number, text: string, raw: string }[]} */
  const lines = []
  for (let i = 0; i < raw.length; i += 1) {
    const stripped = stripComment(raw[i])
    if (stripped.trim() === '') {
      // Las líneas vacías cuentan dentro de bloques literales: se conservan como marcadores.
      lines.push({ indent: -1, text: '', raw: raw[i] })
      continue
    }
    lines.push({ indent: stripped.match(/^ */)[0].length, text: stripped.trim(), raw: raw[i] })
  }
  let pos = 0
  const skipBlank = () => {
    while (pos < lines.length && lines[pos].indent === -1) pos += 1
  }

  function parseBlock(indent) {
    skipBlank()
    if (pos >= lines.length || lines[pos].indent < indent) return null
    const first = lines[pos]
    if (first.text === '-' || first.text.startsWith('- ')) return parseSequence(first.indent)
    return parseMap(first.indent)
  }

  function parseSequence(indent) {
    const out = []
    for (;;) {
      skipBlank()
      const line = lines[pos]
      if (!line || line.indent !== indent || !(line.text === '-' || line.text.startsWith('- '))) break
      const rest = line.text === '-' ? '' : line.text.slice(2).trimStart()
      if (rest === '') {
        pos += 1
        out.push(parseBlock(indent + 1))
      } else if (looksLikeMapEntry(rest)) {
        // «- clave: valor»: el resto de la línea es la primera entrada de un mapa con sangría implícita.
        const inner = indent + (line.text.length - rest.length)
        lines[pos] = { indent: inner, text: rest, raw: line.raw }
        out.push(parseMap(inner))
      } else {
        pos += 1
        out.push(parseScalarOrFlow(rest))
      }
    }
    return out
  }

  function parseMap(indent) {
    const out = {}
    for (;;) {
      skipBlank()
      const line = lines[pos]
      if (!line || line.indent !== indent) break
      if (line.text === '-' || line.text.startsWith('- ')) break
      const entry = splitEntry(line.text)
      if (!entry) throw new Error(`YAML: línea no soportada: ${line.text}`)
      const [key, value] = entry
      if (Object.hasOwn(out, key)) throw new Error(`YAML: clave duplicada ${key}`)
      pos += 1
      if (value === '') {
        skipBlank()
        const next = lines[pos]
        if (next && next.indent > indent) out[key] = parseBlock(next.indent)
        else if (next && next.indent === indent && (next.text === '-' || next.text.startsWith('- '))) out[key] = parseSequence(indent)
        else out[key] = null
      } else if (/^[|>][-+]?$/.test(value)) {
        out[key] = parseBlockScalar(value, indent)
      } else {
        out[key] = parseScalarOrFlow(value)
      }
    }
    return out
  }

  function parseBlockScalar(header, parentIndent) {
    const body = []
    let blockIndent = null
    while (pos < lines.length) {
      const line = lines[pos]
      if (line.indent === -1 && line.raw.trim() === '') {
        body.push('')
        pos += 1
        continue
      }
      // Un bloque literal conserva el `#` de sus líneas: se relee la línea cruda, no la sin comentarios.
      const rawLine = line.raw
      const ind = rawLine.match(/^ */)[0].length
      if (ind <= parentIndent) break
      if (blockIndent === null) blockIndent = ind
      body.push(rawLine.slice(Math.min(blockIndent, ind)))
      pos += 1
    }
    while (body.length && body[body.length - 1] === '') body.pop()
    const folded = header.startsWith('>')
    const joined = folded ? body.join(' ') : body.join('\n')
    return header.endsWith('-') ? joined : `${joined}\n`
  }

  const result = parseBlock(0)
  skipBlank()
  if (pos < lines.length) throw new Error(`YAML: contenido no interpretado cerca de «${lines[pos].text}»`)
  return result
}

function stripComment(line) {
  let quote = null
  for (let i = 0; i < line.length; i += 1) {
    const c = line[i]
    if (quote) {
      if (c === '\\' && quote === '"') i += 1
      else if (c === quote) quote = null
    } else if (c === '"' || c === "'") {
      // Una comilla solo abre un escalar entrecomillado al principio de un valor; en medio de un texto plano es un apóstrofo.
      const before = line.slice(0, i).trimEnd()
      if (before === '' || /[:,[{-]$/.test(before)) quote = c
    } else if (c === '#' && (i === 0 || /\s/.test(line[i - 1]))) {
      return line.slice(0, i).trimEnd()
    }
  }
  return line.trimEnd()
}

/** `clave: valor` o `clave:`; devuelve null si la línea no es una entrada de mapa. */
function splitEntry(text) {
  let m = text.match(/^("(?:[^"\\]|\\.)*"|'(?:[^']|'')*')\s*:(?:\s+(.*))?$/)
  if (m) return [unquote(m[1]), (m[2] ?? '').trim()]
  m = text.match(/^([^\s:#{}[\],&*!|>'"%@`-][^:]*?|-[^\s:][^:]*?)\s*:(?:\s+(.*))?$/)
  if (!m) return null
  return [m[1], (m[2] ?? '').trim()]
}

const looksLikeMapEntry = (text) => !/^[{[]/.test(text) && splitEntry(text) !== null

function unquote(s) {
  if (s.startsWith('"')) return s.slice(1, -1).replace(/\\(.)/g, (_, c) => ({ n: '\n', t: '\t', '"': '"', '\\': '\\' })[c] ?? c)
  return s.slice(1, -1).replace(/''/g, "'")
}

function parseScalarOrFlow(value) {
  if (/^[&*!]/.test(value)) throw new Error(`YAML: anclas, alias y etiquetas no soportados: ${value}`)
  if (value.startsWith('{') || value.startsWith('[')) {
    const flow = new FlowReader(value)
    const node = flow.parse()
    flow.end()
    return node
  }
  return scalar(value)
}

function scalar(value) {
  if (value.startsWith('"') || value.startsWith("'")) {
    const q = value[0]
    const re = q === '"' ? /^"(?:[^"\\]|\\.)*"$/ : /^'(?:[^']|'')*'$/
    if (!re.test(value)) throw new Error(`YAML: cadena entrecomillada no soportada: ${value}`)
    return unquote(value)
  }
  if (value === 'true') return true
  if (value === 'false') return false
  return value
}

class FlowReader {
  constructor(text) {
    this.s = text
    this.i = 0
  }

  ws() {
    while (this.i < this.s.length && /\s/.test(this.s[this.i])) this.i += 1
  }

  end() {
    this.ws()
    if (this.i !== this.s.length) throw new Error(`YAML: texto tras el valor en línea: ${this.s}`)
  }

  parse() {
    this.ws()
    const c = this.s[this.i]
    if (c === '{') return this.map()
    if (c === '[') return this.seq()
    return this.item()
  }

  item() {
    this.ws()
    const c = this.s[this.i]
    if (c === '"' || c === "'") {
      const start = this.i
      this.i += 1
      while (this.i < this.s.length) {
        if (c === '"' && this.s[this.i] === '\\') this.i += 2
        else if (this.s[this.i] === c) {
          if (c === "'" && this.s[this.i + 1] === "'") this.i += 2
          else break
        } else this.i += 1
      }
      this.i += 1
      return scalar(this.s.slice(start, this.i))
    }
    const start = this.i
    while (this.i < this.s.length && !/[,\]}]/.test(this.s[this.i]) && !(this.s[this.i] === ':' && /\s/.test(this.s[this.i + 1] ?? ' '))) this.i += 1
    return scalar(this.s.slice(start, this.i).trim())
  }

  map() {
    this.i += 1
    const out = {}
    for (;;) {
      this.ws()
      if (this.s[this.i] === '}') {
        this.i += 1
        return out
      }
      const key = this.item()
      this.ws()
      if (this.s[this.i] !== ':') throw new Error(`YAML: falta «:» en el mapa en línea: ${this.s}`)
      this.i += 1
      out[String(key)] = this.parse()
      this.ws()
      if (this.s[this.i] === ',') this.i += 1
      else if (this.s[this.i] !== '}') throw new Error(`YAML: mapa en línea mal cerrado: ${this.s}`)
    }
  }

  seq() {
    this.i += 1
    const out = []
    for (;;) {
      this.ws()
      if (this.s[this.i] === ']') {
        this.i += 1
        return out
      }
      out.push(this.parse())
      this.ws()
      if (this.s[this.i] === ',') this.i += 1
      else if (this.s[this.i] !== ']') throw new Error(`YAML: secuencia en línea mal cerrada: ${this.s}`)
    }
  }
}
