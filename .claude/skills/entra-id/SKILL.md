---
name: entra-id
description: Integración con Microsoft Entra ID (OIDC) y su convivencia con usuarios locales. Úsala al escribir, probar o revisar el inicio de sesión con Entra, la configuración por organización, la vinculación de cuentas, el aprovisionamiento JIT, la correspondencia de grupos con roles, el simulador OIDC, el cierre de sesión o cualquier llamada a Microsoft Graph.
---

# Microsoft Entra ID

Plan: módulo `AUTH` (paso 1.4), D-12 (emparejamiento por defecto, JIT opcional), D-13 (grupos → roles en el MVP; → equipos en la fase 2, `SYNC`), D-17 (MFA obligatoria para locales), D-32 (simulador OIDC en desarrollo; Entra real solo en staging).

## Flujo: Authorization Code + PKCE, siempre

1. La API genera `state`, `nonce` y `code_verifier`, los guarda **en la sesión del servidor** y redirige al endpoint de autorización del tenant de Entra con `code_challenge` (S256).
2. En el callback: comprobar `state` contra la sesión (un solo uso), canjear el `code` con `code_verifier` y el secreto o certificado de la aplicación.
3. **Validar el `id_token`**, sin atajos:
   - Firma con las claves del JWKS del tenant (en caché, con rotación).
   - `iss` = `https://login.microsoftonline.com/<tid>/v2.0` del tenant **configurado**, nunca el endpoint `common` aceptado a ciegas.
   - `aud` = el `client_id` de la organización.
   - `tid` = el tenant configurado para esa organización.
   - `nonce` = el de la sesión.
   - `exp`, `nbf` e `iat`, con un margen de reloj pequeño.
4. Identidad estable: **`oid` + `tid`**. **Nunca** el correo, el `upn` ni `preferred_username` como clave: cambian y pueden reasignarse.
5. Regenerar el id de sesión tras el inicio de sesión (fijación de sesión).

## Configuración por organización

- Cada organización configura su tenant (`tid`), `client_id` y secreto o certificado desde la UI de administración. **El secreto se guarda cifrado** y nunca vuelve al cliente (solo «configurado» y su fecha de caducidad, con aviso antes de que caduque).
- Dominios de correo permitidos para emparejar.
- Opciones: JIT sí/no (D-12), grupos → roles (D-13), y si los usuarios locales siguen permitidos.

## Vinculación y aprovisionamiento

- **Emparejamiento (por defecto)**: la persona ya existe en la organización (alta manual o CSV) con un correo de un dominio permitido. El primer inicio de sesión con Entra vincula `oid`+`tid` a esa persona, **una vez**, y queda auditado. Después, el vínculo manda; un cambio de correo en Entra no desvincula.
- **JIT (opcional)**: si no existe, se crea con el rol mínimo (Empleado) y sin equipo, pendiente de que un administrador la ubique. Nunca con un rol elevado.
- Una cuenta local y una de Entra **no se fusionan solas**: vincular una cuenta local existente a Entra lo hace un administrador o la propia persona autenticada en ambas.

## Grupos → roles

- El `id_token` trae `groups` (IDs, no nombres) si la aplicación lo tiene configurado.
- **Overage**: con más de 200 grupos, el token no trae `groups` sino una indicación de *overage* (`_claim_names`/`hasgroups`). Hay que pedirlos a Microsoft Graph (`/me/getMemberObjects` o `/users/{oid}/transitiveMemberOf`) con permiso de aplicación mínimo. **Este caso lo prueba el E2E de staging contra Entra real** (D-32): el simulador no basta.
- La correspondencia grupo → rol con ámbito se aplica en cada inicio de sesión: quitar a alguien del grupo le quita el rol en el siguiente. Nunca se concede por grupo un rol con ámbito `organizacion` sin confirmación de un Admin de organización.

## MFA

- Usuarios locales: TOTP obligatorio (D-17).
- Usuarios de Entra: la MFA la exige Entra (acceso condicional). La aplicación puede leer `amr` para mostrarlo, pero **no duplica** la MFA.

## Cierre de sesión

- Cierre local siempre; cierre en Entra (front-channel logout) opcional por organización.
- Deshabilitar una cuenta en Entra no cierra sesiones activas en la aplicación: la sesión local tiene una duración máxima e inactividad acotadas, y la sincronización de la fase 2 (`SYNC`) revocará sesiones de cuentas deshabilitadas.

## Simulador OIDC (desarrollo y CI)

- Un contenedor de proveedor OIDC de pruebas en la pila de desarrollo emite tokens con `tid`, `oid`, `groups` y el caso de *overage* simulado. Los tests de AUTH cubren con él cada validación del paso 3 **en negativo**: firma incorrecta, `iss`, `aud`, `tid` o `nonce` ajenos, token caducado, `state` reutilizado.
- **Nunca** se usa un tenant de Entra de producción en desarrollo ni en CI.
- Ningún `client_secret`, `tid` real ni correo real en el repositorio (público).

## Antes de cerrar algo de Entra

- [ ] ¿PKCE, `state` de un solo uso y validación completa del `id_token`?
- [ ] ¿Vínculo por `oid`+`tid`, nunca por correo?
- [ ] ¿Secreto cifrado y sin volver al cliente?
- [ ] ¿JIT solo si la organización lo activa, y con rol mínimo?
- [ ] ¿*Overage* resuelto con Graph y pendiente de prueba real en staging?
- [ ] ¿Tests negativos con el simulador?
- [ ] ¿Revisado por `security-reviewer`?
