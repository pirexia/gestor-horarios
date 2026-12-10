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
| 0.8 | `explorer` | Entrega 4, briefing | 196206 | 37 | 4,6 | 5303 |  |
| 0.8 | `implementer` | Entrega 4, tramo 1 (tablas) | 231832 | 31 | 7,5 | 7478 | 865 pasados, 7 omitidos (Core) |
| 0.8 | `implementer` | Entrega 4, tramo 2 (E2E) | 126487 | 18 | 3,3 | 7027 | E2E real 14/14 |
| 0.8 | `db-reviewer` | Entrega 4 | 135265 | 13 | 1,4 | 10405 | 1 medio, 2 bajos |
| 0.8 | `security-reviewer` | Entrega 4 | 142567 | 15 | 1,8 | 9504 | 3 bajos |
| 0.8 | `implementer` | Entrega 4, tramo 3 (correcciones y docs) | 154675 | 16 | 4,0 | 9667 | 299/299 (afectados) |
| 0.8 | `verificador` | Entrega 4, suite completa | 34188 | 14 | 2,4 | 2442 | Pest en rojo por contenedor equivocado; repetido por la sesión: 900 pasados, 7 omitidos |
| 0.8 | `doc-precheck` | Cierre del paso | 58785 | 3 | 0,4 | 19595 | 2 cabeceras desactualizadas |
| 0.8 | `doc-reviewer` | Cierre del paso | 214334 | 22 | 2,0 | 9742 | 4 medios, 5 bajos |
| 0.8 | `janitor` | Entrega 4, dos issues y un comentario | 58757 | 8 | 0,9 | 7345 | #91, #92 |
| 0.9 | `explorer` | Entrega 2, briefing | 121541 | 34 | 2,9 | 3575 | 9 ambigüedades, 1 requiere decisión |
| 0.9 | `implementer` | Entrega 2 (un tramo) | 270669 | 42 | 16,2 | 6444 | 1116 pasados, 7 omitidos; E2E real 18/18 |
| 0.9 | `janitor` | Entrega 2, PR #98, issue #99 y espera de CI | 63548 | 11 | 3,8 | 5777 | 8/8 checks en verde |
| 0.9 | `explorer` | Entrega 3, briefing | 176310 | 29 | 4,0 | 6080 | 9 ambigüedades, 1 requirió decisión |
| 0.9 | `implementer` | Entrega 3, tramo 1 (plataforma y colas) | 292408 | 73 | 18,9 | 4006 | 1185 pasados, 7 omitidos |
| 0.9 | `implementer` | Entrega 3, tramo 2 (sincronización y E2E de consola) | 191037 | 52 | 11,0 | 3674 | 1188 pasados, 7 omitidos; E2E real 20/20 |
| 0.9 | `janitor` | Entrega 3, PR #100 y espera de CI | 60751 | 7 | 3,1 | 8679 | API en rojo: REQ-CORE-054 contra el E2E de consola |
| 0.9 | `implementer` | Entrega 3, arreglo del CI (paso propio de consola) | 82403 | 18 | 3,1 | 4578 | REQ-CORE-054 ejecutado de verdad; E2E real 20/20 |
| 0.9 | `janitor` | Entrega 3, espera de CI y mezcla | 50905 | 6 | 2,4 | 8484 | 8/8 checks; #100 mezclado |
| 0.9 | `explorer` | Entrega 4, briefing | 126306 | 29 | 2,9 | 4355 | 10 puntos, ninguno requirió decisión |
| 0.9 | `implementer` | Entrega 4, tramo 1 (API) | 105686 | 19 | 7,1 | 5562 | 1205 pasados, 8 omitidos |
| 0.9 | `implementer` | Entrega 4, tramo 2 (web y E2E de idioma) | 100415 | 26 | 3,9 | 3862 | E2E real 24/24, Vitest 33/33 |
| 0.9 | `janitor` | Entrega 4, PR #102, issue #103 y espera de CI | 62580 | 9 | 3,8 | 6953 | 8/8 checks; #102 mezclado |
| 0.9 | `security-reviewer` | Cierre del paso | 200397 | 41 | 6,5 | 4888 | 3 medios, 7 bajos |
| 0.9 | `db-reviewer` | Cierre del paso | 83804 | 12 | 1,9 | 6984 | 3 bajos, 4 riesgos aceptados |
| 0.9 | `implementer` | Cierre, correcciones de revisión | 185425 | 56 | 10,6 | 3311 | 1228 pasados, 8 omitidos |
| 0.9 | `implementer` | Cierre, documentación del §16 | 136301 | 23 | 2,7 | 5926 | 7 skills, SYSADMIN, RUNBOOK, RAT |
| 0.9 | `doc-precheck` | Cierre del paso | 68255 | 10 | 0,8 | 6826 | 1 ❌ real (memory.md) |
| 0.9 | `doc-reviewer` | Cierre del paso | 140242 | 34 | 3,0 | 4125 | 3 medios, 6 bajos |

## Resumen por tipo de agente

| Agente | Observaciones | Media tokens | Mediana | Tok/llamada |
|--------|--------------:|-------------:|--------:|------------:|
| `db-reviewer` | 4 | 117217 | 134462 | 9976 |
| `doc-precheck` | 1 | 58785 | 58785 | 19595 |
| `doc-reviewer` | 1 | 214334 | 214334 | 9742 |
| `explorer` | 3 | 167752 | 156438 | 6452 |
| `implementer` | 10 | 194436 | 219330 | 8642 |
| `janitor` | 4 | 55495 | 55861 | 9249 |
| `security-reviewer` | 4 | 128542 | 147310 | 8569 |
| `verificador` | 2 | 30824 | 30824 | 2802 |
