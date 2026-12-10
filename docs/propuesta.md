# Propuesta del Equipo 9 · API Escolar

**ESCOM-IPN · Sistemas Distribuidos · 7CV1 · Semestre 27/1**

## Problema

El equipo cuenta con SchoolHub, una aplicación web PHP que centraliza usuarios, grupos y calificaciones. El prototipo guarda todos los datos en un archivo JSON y ejecuta el backend en una sola instancia. Una captura de calificaciones y una actualización de grupo pueden coincidir y competir por la escritura. Una falla del servidor interrumpe el acceso de todos los usuarios.

## Usuarios

- El personal administrativo registra alumnos y docentes, organiza grupos, gestiona incidencias y supervisa el sistema.
- Los docentes consultan sus grupos, registran asistencia y califican a los alumnos asignados.
- Los alumnos consultan su historial y envían solicitudes de justificación.
- Los tutores consultan los expedientes de los alumnos asociados a su cuenta.

## Alcance

Se conserva el panel web y se documenta la API de alumnos, grupos y calificaciones. La solución usa Google Cloud. La fase inicial contempla PHP en contenedores Cloud Run, Cloud SQL para datos académicos y Firestore para sesiones. La fase final traslada la ejecución a GKE y permite escalar por separado identidad, catálogo, expedientes y operaciones.

El alcance incluye el control de acceso por rol, cifrado en tránsito, secretos administrados, monitoreo, balanceo y un piloto con datos ficticios. El equipo demostrará que el catálogo conserva la atención de solicitudes mientras Kubernetes reemplaza un pod. La aceptación técnica se apoya en la disponibilidad mensual de al menos 99.9 %, el p95 menor a 300 ms y menos de 0.5 % de respuestas 5xx.

## Evidencia

El repositorio concentra el código PHP, la definición de la infraestructura, la API OpenAPI, la bitácora y el procedimiento de verificación. El equipo registra las contribuciones individuales con el historial de Git y revisa los resultados locales junto con las métricas del entorno en nube.

