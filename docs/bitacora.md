# Bitácora · Equipo 9

## Antecedentes comprobables

| Evidencia | Registro |
| --- | --- |
| Prototipo escolar | Historial de Git con panel web, endpoints PHP y almacenamiento JSON. |
| Diseño inicial | La presentación de Fase 1 fija Google Cloud, Cloud Run, Cloud SQL, Firestore y los SLO del servicio. |
| Calendario académico | El PDF de convocatoria define siete fases, checkpoints, demo y exposición. El repositorio no contiene actas de esos hitos. |

## 9 de diciembre de 2026

| Fase | Trabajo y evidencia en el repositorio |
| --- | --- |
| F1–F2 | Se incorporaron las decisiones de la presentación, el mapa de fases y la definición de SLI/SLO. |
| F3–F4 | Cuatro particiones de PostgreSQL, transacciones para escrituras, balanceo mediante Services y HPA para catálogo y expedientes. |
| F5 | Hash Argon2id, sesión del servidor, autorización por rol, TLS, NetworkPolicy y roles SQL. El perfil de GKE usa Secret Manager y Workload Identity. |
| F6 | API OpenAPI, recursos v1 y contenedores para NGINX y PHP-FPM. Se agregó configuración para desplegar el checkpoint en Cloud Run. |
| F7 | Despliegue declarativo de los cuatro servicios en Kubernetes, observabilidad y prueba reproducible con reemplazo de un pod. |

Durante el primer ensayo el HPA pidió pasar de dos a cuatro pods. PostgreSQL se detuvo en el entorno de arranque y la corrida no confirmó el reemplazo. Se ajustó la importación de imágenes locales y el orden de carga de los datos antes del segundo ensayo. El segundo ensayo confirmó el reemplazo, el escalado de dos a cuatro réplicas y 3,009 respuestas 200 de 3,027 solicitudes. Por demoras del registro, en el segundo clúster se precargaron CoreDNS y Metrics Server con los binarios de la misma versión de k3s.

### Cierre de costos y alertas

Se cambió la documentación financiera y el material de exposición a pesos mexicanos. Se verificó la creación de la alerta mensual de gasto real con objetivo de 0.00 MXN. Se creó `schoolhub-equipo9-sdk334` en Google Cloud y la consulta de facturación devolvió `billingEnabled: false`. La modalidad de entrega usa Kubernetes local para conservar el gasto de nube en cero.

## Contribuciones individuales

Ejecutar `git shortlog -sn --all` y `git log --all --stat` para revisar autores y cambios. Los dos nombres que figuran en el historial original son `jonathan uriel paredes martinez` y `sdk334`. El equipo debe validar la correspondencia con el padrón y registrar trabajo fuera de Git antes de entregar la coevaluación. La asistencia de Codex se declara en el reporte.

