# Evidencia de seguridad · Kubernetes local

La verificación usa un clúster k3d de dos nodos, cuentas ficticias y un certificado local. Los comandos se ejecutaron en el namespace `schoolhub`.

| Control | Resultado observado |
| --- | --- |
| HTTPS y cookie de sesión | El cliente Node confió en el certificado de la demo. La cookie emitida incluyó Secure, HttpOnly y SameSite Strict. |
| Exposición de archivos | `/data/database.json` y `/api/debug_log.txt` respondieron 404. |
| Sesión obligatoria | Solicitar alumnos sin sesión devolvió 401. El código de recuperación exigió sesión administrativa. |
| Roles escolares | Alumno, tutor y docente consultaron únicamente las calificaciones del alumno vinculado. El alumno recibió 403 al acceder a mantenimiento o intentar dar de alta una cuenta. |
| Escrituras académicas | El docente guardó la calificación de su alumno y recibió 403 al intentar modificar la de otro grupo. |
| Cierre de sesión | La cookie dejó de autorizar tras cerrar la sesión. |
| TLS de base de datos | PostgreSQL informó `ssl=on`, mínimo TLSv1.3. PHP conectó con `sslmode=verify-full`. |
| Particiones | PostgreSQL reportó cuatro particiones físicas en el árbol de `schoolhub.collections`. |
| Mínimo privilegio de base | Bajo el rol `schoolhub_operaciones`, PostgreSQL reportó `UPDATE 0` al intentar actualizar la colección de calificaciones. |
| Mínimo privilegio de Kubernetes | `kubectl auth can-i list secrets` como ServiceAccount de catálogo devolvió `no`. |
| Segmentación | Se aplicaron las políticas `default-deny`, `dns`, `gateway`, `api`, `postgres` y `seed`. |

Los controles administrados de Cloud Armor, Secret Manager, Firestore, IAM de GCP, Cloud SQL y el certificado del dominio requieren evidencia del proyecto de Google Cloud del equipo.

