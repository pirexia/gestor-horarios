---
name: i18n
description: Reglas de internacionalización del proyecto. Úsala al escribir cualquier texto visible, correo, notificación (in-app, Teams), evento de calendario (ICS), exportación o campo editable por la organización, y al añadir un idioma nuevo.
---

# Internacionalización

Idiomas iniciales: **es-ES (por defecto), en y pt-PT**, con **registro de idiomas ampliable** (D-18): añadir un idioma es añadir una entrada al registro y sus ficheros, sin tocar código. El idioma se elige **por usuario**; la organización fija el idioma por defecto.

## Tres capas, no una

1. **Interfaz**: ningún literal en el código (`INV-009`). Todo por clave.
2. **Comunicaciones generadas**: correos, avisos en la aplicación, mensajes a Teams, resúmenes de guardia, títulos y descripciones de eventos ICS y exportaciones se emiten **en el idioma del destinatario**. Un mensaje a un canal de Teams va en el idioma por defecto de la organización.
3. **Contenido de la organización**: nombres de tipos de turno, tipos de ausencia, plantillas de guardia. Campos multi-idioma con idioma de respaldo.

La capa 2 es la que se olvida y la que no se puede añadir después sin reescribir.

## Registro de idiomas y comprobaciones (paso 0.9)

- **API**: `apps/api/config/locales.php` es el registro (código BCP-47 → directorio de `lang/`; por defecto `es-ES`: `es`, `en`, `pt-PT` → `pt_PT`). Formato plano, una línea por idioma, porque `lint:i18n` de la web lo lee sin ejecutar PHP. `APP_LOCALE` y `APP_FALLBACK_LOCALE` valen `es`.
- **Paridad**: mismas claves, valores no vacíos y mismos parámetros (`:attribute`, `{seconds}`) en todos los idiomas, y toda clave literal de `__()`, `trans()`, `trans_choice()` o `$fail(…)->translate()` existe.
- **`lint:i18n` (web)** revisa también `src/modules/*/locales/*.json`, los literales en plantillas (nodos de texto y atributos `aria-label`, `title`, `placeholder`, `alt`, `label`…, incluso `:title="'…'"`) y `document.title`/`alert`/`confirm`/`prompt`, y cruza su registro con el de la API: sin `apps/api` visible solo avisa, y con `CI=true` falla.
- **Clave ausente, API**: en `local` y `testing` lanza excepción; en el resto registra `i18n.missing_key` (clave e idioma, sin valores) y responde con el texto es-ES. Las claves `validation.*` las deja pasar el manejador a propósito (issue #103: faltan los `validation.php`). Una clave dinámica solo la cubre este manejador.
- **Clave ausente, web**: en desarrollo (`DEV`) y en `test` lanza excepción; en producción hace `console.error('i18n.missing_key', …)` y `vue-i18n` cae al respaldo es-ES.

## Reglas prácticas

- El idioma del destinatario se resuelve **al generar**, no al encolar: el job lo recibe en su payload.
- Fechas, horas, números y monedas según la localización del usuario; **la hora se muestra en la zona de la ubicación del turno** y, si difiere de la del usuario, se indica (skill `tiempo-y-turnos`).
- Primer día de la semana según la localización (lunes en es-ES y pt-PT).
- Nunca concatenes fragmentos traducidos: una clave por frase completa con parámetros.
- Plurales con el sistema de pluralización, no con condicionales.
- Toda clave nueva va a es-ES, en y pt-PT **en el mismo commit**, aunque sea con el texto es-ES pendiente de traducir.
- Traducción de claves pendientes: hasta ~15 claves no legales, la sesión directamente; con más, `traductor` (Haiku) después de `implementer`. Placeholders intactos y paridad comprobada por test.
- **pt-PT, no pt-BR** (ver `traductor`).
- **Excepción**: textos legales, de consentimiento, de privacidad, el acuerdo de teletrabajo y lo relativo a salud **no se traducen automáticamente**: los traduce una persona o Sonnet con revisión. Mientras, la clave queda en es-ES en los tres ficheros y se anota como pregunta abierta. Además son borradores hasta que el DPO los valide (D-35).
- Antes de cerrar un módulo, informe de cobertura de traducción.
