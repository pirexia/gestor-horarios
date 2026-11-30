# `CHECK` sobre tablas con datos: patrón `NOT VALID`

Ampliar o corregir un `CHECK` con `ADD CONSTRAINT ... CHECK (...)` sin `NOT VALID` sobre una tabla que ya puede tener filas en producción: ese `ADD CONSTRAINT` a secas obliga a PostgreSQL a validar **todas** las filas existentes bajo un lock `ACCESS EXCLUSIVE` mientras dura el escaneo — bloquea lecturas y escrituras de esa tabla por la duración completa del escaneo. Patrón correcto, en dos sentencias:

```sql
ALTER TABLE t DROP CONSTRAINT t_check;
ALTER TABLE t ADD CONSTRAINT t_check CHECK (...) NOT VALID;
ALTER TABLE t VALIDATE CONSTRAINT t_check; -- solo SHARE UPDATE EXCLUSIVE, no bloquea lecturas/escrituras
```

Sobre una tabla nueva o verificablemente vacía en todos los entornos (el `CHECK` va en la misma migración que crea la tabla), el `ADD CONSTRAINT` sin `NOT VALID` es inocuo y no hace falta el patrón de tres sentencias — la regla es para **ampliar o corregir** un `CHECK` ya desplegado sobre una tabla que ya puede tener filas. Lección heredada de plataforma-educativa, donde dos migraciones repitieron el patrón bloqueante sobre tablas que entonces estaban vacías.
