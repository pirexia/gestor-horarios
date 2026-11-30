# Métricas de subagentes

Registro del gasto de cada subagente, para calibrar el tamaño de los tramos de `implementer` y el uso de revisores (skill `ahorro-de-cuota`, punto 4).

**Cómo se mantiene.** Al terminar cada subagente se añade una fila con los datos de su aviso de fin (`subagent_tokens`, `tool_uses`, `duration_ms`). En una reanudación el aviso muestra cifras **acumuladas**: se anota el **delta**. Al cerrar cada paso se recalculan media, mediana y tokens por llamada **por tipo de agente** y se decide el número de tramos del paso siguiente. Con menos de 5 observaciones por tipo, las cifras son orientativas.

**Limitación.** `subagent_tokens` parece contar solo tokens nuevos, no las lecturas de caché. Sirve para comparar tramos entre sí, no como coste real.

**Referencia heredada** (plataforma-educativa, solo orientativa): un `implementer` de un paso grande rondó 700 k tokens en ~200 llamadas; un `verificador` de suite completa, ~35 k; un `traductor` pequeño, ~30 k solo de arranque.

## Registro

| Paso | Agente | Tramo / pasada | Tokens | Llamadas | Min | Tok/llamada | Notas |
|------|--------|----------------|-------:|---------:|----:|------------:|-------|

## Resumen por tipo de agente

| Agente | Observaciones | Media tokens | Mediana | Tok/llamada |
|--------|--------------:|-------------:|--------:|------------:|
