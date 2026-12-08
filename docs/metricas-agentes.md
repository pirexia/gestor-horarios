# Métricas de subagentes

Registro del gasto de cada subagente, para calibrar el tamaño de los tramos de `implementer` y el uso de revisores (skill `ahorro-de-cuota`, punto 4).

**Cómo se mantiene.** Al terminar cada subagente se añade una fila con los datos de su aviso de fin (`subagent_tokens`, `tool_uses`, `duration_ms`). En una reanudación el aviso muestra cifras **acumuladas**: se anota el **delta**. Al cerrar cada paso se recalculan media, mediana y tokens por llamada **por tipo de agente** y se decide el número de tramos del paso siguiente. Con menos de 5 observaciones por tipo, las cifras son orientativas.

**Limitación.** `subagent_tokens` parece contar solo tokens nuevos, no las lecturas de caché. Sirve para comparar tramos entre sí, no como coste real.

**Referencia heredada** (plataforma-educativa, solo orientativa): un `implementer` de un paso grande rondó 700 k tokens en ~200 llamadas; un `verificador` de suite completa, ~35 k; un `traductor` pequeño, ~30 k solo de arranque.

## Registro

| Paso | Agente | Tramo / pasada | Tokens | Llamadas | Min | Tok/llamada | Notas |
|------|--------|----------------|-------:|---------:|----:|------------:|-------|
| 0.8 | `explorer` | Entrega 2, briefing | 150613 | 13 | 2,8 | 11586 | |
| 0.8 | `implementer` | Entrega 2, tramo 1 (`organizations`) | 269343 | 30 | 11,7 | 8978 | Reversión sin probar: comando denegado por permisos |
| 0.8 | `implementer` | Entrega 2, tramo 2 (`branches`, `people`) | 221659 | 27 | 8,3 | 8210 | |
| 0.8 | `db-reviewer` | Entrega 2 | 167187 | 14 | 1,6 | 11942 | 2 medios, 2 bajos |
| 0.8 | `security-reviewer` | Entrega 2 | 181441 | 22 | 2,1 | 8247 | 1 medio, 3 bajos |
| 0.8 | `implementer` | Entrega 2, correcciones (reanudación) | 58718 | 9 | 7,1 | 6524 | Tokens como delta; llamadas y minutos, los del aviso |
| 0.8 | `db-reviewer` | Entrega 2, segunda ronda (reanudación) | 32758 | 4 | 0,6 | 8190 | Sin hallazgos nuevos |
| 0.8 | `security-reviewer` | Entrega 2, segunda ronda (reanudación) | 38105 | 5 | 0,9 | 7621 | 1 bajo previo |
| 0.8 | `janitor` | Entrega 2, dos issues | 51503 | 2 | 1,4 | 25752 | #84 y #85 |
| 0.8 | `verificador` | Entrega 2, suite completa | 27459 | 8 | 3,3 | 3432 | 671 pasados, 7 omitidos |
| 0.8 | `explorer` | Entrega 3, briefing | 156438 | 28 | 3,7 | 5587 | Detecta dependencia de `modules` |
| 0.8 | `implementer` | Entrega 3, tramo 1 | 231679 | 23 | 10,0 | 10073 | 780 pasados, 7 omitidos |
| 0.8 | `implementer` | Entrega 3, tramo 2 | 242254 | 37 | 11,7 | 6547 | 808 pasados, 7 omitidos (Core) |
| 0.8 | `implementer` | Entrega 3, tramo 3 | 190713 | 28 | 6,5 | 6811 | 849 pasados, 7 omitidos |
| 0.8 | `db-reviewer` | Entrega 3 | 133658 | 16 | 1,4 | 8354 | 3 bajos |
| 0.8 | `security-reviewer` | Entrega 3 | 152054 | 18 | 2,0 | 8447 | 2 bajos y requisitos posteriores |
| 0.8 | `implementer` | Entrega 3, correcciones (reanudación) | 217000 | 6 | 4,0 | 36167 | 855 pasados, 7 omitidos |
| 0.8 | `janitor` | Entrega 3, push y PR | 56058 | 8 | 0,7 | 7007 | #87 |
| 0.8 | `janitor` | Entrega 3, tres issues | 55663 | 4 | 1,8 | 13916 | #88 a #90 |

## Resumen por tipo de agente

| Agente | Observaciones | Media tokens | Mediana | Tok/llamada |
|--------|--------------:|-------------:|--------:|------------:|
