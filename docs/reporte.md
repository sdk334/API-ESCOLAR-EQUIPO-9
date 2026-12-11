{{PORTADA Reporte final}}

Desarrollamos SchoolHub para administrar cuentas, grupos, materias y expedientes escolares. Partimos del panel que ya teníamos en PHP y dividimos la API en cuatro servicios que podemos desplegar por separado en Kubernetes. Pasamos los datos a PostgreSQL y usamos un gateway HTTPS para servir el panel y enviar cada petición al servicio que corresponde.

En la Fase 1 elegimos Google Cloud. Propusimos Cloud Run para la fase de contenedores y GKE para la arquitectura final, con Cloud SQL para los datos académicos y Firestore para las sesiones. Para la demostración corrimos los contenedores en Kubernetes local con PostgreSQL y Metrics Server.

**Repositorio del proyecto.** Consulta el código y los entregables del Equipo 9 en la [rama de entrega de SchoolHub en GitHub](https://github.com/sdk334/API-ESCOLAR-EQUIPO-9/tree/codex/entrega-schoolhub).

**Evidencias.** Las capturas de facturación, Kubernetes y SchoolHub están en los [anexos del reporte](https://github.com/sdk334/API-ESCOLAR-EQUIPO-9/blob/codex/entrega-schoolhub/output/pdf/SchoolHub-Anexos-Evidencia.pdf).

**Contenido**

1. Problema, usuarios y alcance
2. Fases 1 y 2 · Modelo de servicio y SLO
3. Fase 3 · Partición y persistencia
4. Fase 4 · Balanceo y elasticidad
5. Fase 5 · Seguridad aplicada
6. Fase 6 · API REST y contenedores
7. Fase 7 · Microservicios y observabilidad
8. Prueba de carga y recuperación
9. Estimación y costos reales
10. Conclusiones y contribuciones

<!-- page -->

# 1. Problema, usuarios y alcance

En nuestro prototipo ya podíamos gestionar alumnos, docentes, tutores, grupos, materias, calificaciones, asistencias e incidencias. El panel en JavaScript consultaba la API en PHP. Toda la aplicación corría en una sola instancia y cada cambio obligaba a leer y volver a escribir el archivo JSON completo.

Detectamos un problema al pensar en dos solicitudes al mismo tiempo. Ambas podían leer la misma versión del archivo y la última en guardar podía borrar el cambio de la otra. También dependíamos de un solo servidor. Si se reiniciaba, quedaban interrumpidos hasta los módulos que solo consultaban información.

| Usuario | Necesidad | Ejemplo |
| --- | --- | --- |
| Administración | Organizar cuentas y datos institucionales | Registrar un alumno, crear un grupo y emitir un código de recuperación. |
| Docente | Consultar sus grupos y actualizar expedientes bajo su responsabilidad | Registrar asistencia o guardar calificaciones. |
| Alumno | Consultar su historial y gestionar solicitudes | Revisar calificaciones y enviar un justificante. |
| Tutor | Consultar información de alumnos vinculados | Consultar información, según las reglas del nivel escolar. |

Nos propusimos conservar el panel, exponer tres recursos REST y separar la API por dominio con controles de acceso, datos compartidos entre réplicas, balanceo y observabilidad. Para la demo usamos cuentas ficticias y un catálogo con dos grupos. Así pudimos probar los permisos de cada rol sin usar expedientes reales.

**Qué quisimos comprobar.** La petición debía llegar al servicio correcto y el servidor debía exigir el rol correspondiente. Si una réplica guardaba un cambio, otra debía poder consultarlo. También queríamos ver que Kubernetes reemplazara un pod de Catálogo y medir qué pasó con las peticiones durante el reemplazo.

<!-- page -->

# 2. Fases 1 y 2 · Servicio y SLO

En la presentación inicial propusimos alojar SchoolHub en Google Cloud. Elegimos Cloud Run para ejecutar los contenedores PHP, Cloud SQL para guardar los datos con transacciones y Firestore para las sesiones de corta duración. Planteamos un balanceador HTTPS, Cloud Armor y una red privada para acceder a los datos.

**Fase 1.** Diseñamos el recorrido desde el navegador hasta la API en Cloud Run y de ahí a Cloud SQL y Firestore. En el diseño, Secret Manager entrega las credenciales y Cloud Monitoring y Cloud Logging reúnen las métricas y los registros. Separar los datos de la ejecución nos permitió conservar PHP y el panel al pasar a Kubernetes.

**Fase 2.** Definimos cómo medir éxito, latencia y errores HTTP 5xx durante 30 días. Excluimos los errores 4xx esperados del cálculo de disponibilidad y contamos como fallida una solicitud elegible con error de transporte. Calculamos el p95 sobre las respuestas exitosas y registramos los errores aparte.

| SLI | Objetivo mensual | Interpretación |
| --- | --- | --- |
| Disponibilidad | ≥ 99.9 % | Como máximo una de cada mil solicitudes elegibles puede fallar. |
| Latencia p95 | < 300 ms | Al menos 95 % de respuestas exitosas deben quedar bajo el umbral. |
| Respuestas 5xx | < 0.5 % | Se cuentan los errores HTTP 500–599 y se reportan aparte los fallos de transporte. |

El 99.95 % que citamos en la Fase 1 era una referencia del proveedor. Nuestro objetivo de 99.9 % cubre el recorrido completo de cada solicitud elegible. En 30 días equivale a unos 43.2 minutos de interrupción continua si la demanda es uniforme.

Para medir el objetivo planteamos usar tráfico real y una sonda. Con /readyz probamos la ruta de NGINX a Catálogo y PostgreSQL. Los registros y métricas del balanceador permiten medir errores y tiempos del tráfico elegible. En local usamos una ventana breve para comprobar el procedimiento.

<!-- page -->

# 3. Fase 3 · Partición y persistencia

En PostgreSQL agrupamos los datos por colección. Creamos una tabla padre con partición LIST y cuatro tablas hijas para los dominios de la API. Elegimos JSONB porque nos permitió conservar la estructura que esperaban los módulos PHP y pasar las escrituras a un motor con transacciones.

| Partición | Ejemplos de datos | Servicio que opera el dominio |
| --- | --- | --- |
| identity_data | Usuarios y atributos de seguridad | Identidad |
| catalog_data | Grupos, materias, horarios, talleres, calendario y preferencias | Catálogo |
| records_data | Calificaciones, asistencia, incidencias e inscripciones | Expedientes |
| operations_data | Notificaciones y eventos operativos de aplicación | Operaciones |

**Escrituras.** Cuando llega una operación autorizada, abrimos una transacción y adquirimos un bloqueo asesor. Leemos las colecciones, aplicamos las reglas de negocio y actualizamos las que cambiaron. Si la operación falla antes de confirmar, PostgreSQL revierte los cambios. Con el bloqueo evitamos que dos peticiones reescriban a la vez los datos que leyeron.

**Sesiones.** En la demo guardamos en PostgreSQL el hash del identificador de sesión. Para el perfil de Google Cloud usamos un documento de Firestore por usuario con el hash y la fecha de expiración. Al renovar o cerrar, comprobamos la versión del documento para evitar que una operación atrasada afecte a una sesión más reciente.

**Persistencia.** Usamos una instancia de PostgreSQL en el laboratorio y propusimos Cloud SQL privado para GCP. Las réplicas PHP leen los mismos datos confirmados. El disco persistente conserva los datos al sustituir el pod de PostgreSQL en el mismo nodo. Para tolerar la pérdida de una zona harían falta un despliegue regional y respaldos probados.

**Límite de escrituras.** El bloqueo global evita actualizaciones perdidas, aunque también limita cuántas escrituras podemos procesar a la vez. Con tablas separadas para alumnos, grupos y calificaciones podríamos aplicar bloqueos por entidad y validar relaciones en la base. En esta prueba medimos lecturas y el reemplazo de un pod.

<!-- page -->

# 4. Fase 4 · Balanceo y elasticidad

Colocamos NGINX entre el navegador y los servicios. El gateway sirve el panel y usa el DNS interno para encontrar el Service de Kubernetes asociado a cada ruta. El Service distribuye las conexiones entre los pods listos. Como las réplicas PHP comparten PostgreSQL y las sesiones, una petición puede llegar a cualquiera de ellas.

**Recorrido de una lectura.** El navegador se conecta por HTTPS a NGINX. El gateway envía la petición al Service de Catálogo, un pod listo ejecuta la consulta y PostgreSQL devuelve el resultado. Para GKE propusimos un balanceador de capa 7 con certificado administrado y Cloud Armor.

| Componente | Política o función |
| --- | --- |
| NGINX | Dos réplicas. Sirve el panel y enruta la API. /healthz comprueba el gateway. |
| Catálogo y expedientes | HPA con mínimo 2, máximo 4 y objetivo de 60 % de la CPU solicitada. |
| Identidad y operaciones | Dos réplicas por servicio. Mantienen la sesión y las operaciones disponibles al reemplazar pods. |
| Services | IP virtual interna y distribución entre endpoints listos. |
| Metrics Server | Uso de CPU y memoria medido por pod en el laboratorio. |
| PDB | Un pod disponible como mínimo durante interrupciones voluntarias. |

Distribuimos los pods de un mismo servicio entre nodos cuando hay capacidad. Configuramos comprobaciones distintas para saber si el proceso sigue vivo y si puede atender tráfico. La de disponibilidad de PHP consulta PostgreSQL. Kubernetes deja fuera del servicio a los pods que aún no pasan la comprobación.

**Escalamiento.** Un pico breve puede terminar antes de que el HPA ajuste las réplicas. Por eso guardamos muestras de CPU y del número de réplicas durante la prueba. Así pudimos ver cuándo cambió la cantidad de pods y comparar ese cambio con la carga.

**Recuperación.** Retiramos un pod de Catálogo durante la carga para observar el reemplazo. Las réplicas listas siguieron atendiendo, aunque podían fallar las conexiones en tránsito hacia el pod retirado. Para registrar ese efecto medimos respuestas exitosas, errores y latencia.

<!-- page -->

# 5. Fase 5 · Seguridad aplicada

Aplicamos los permisos en dos lugares. El panel muestra las opciones de cada rol y la API comprueba qué operación y qué datos puede usar la cuenta. También configuramos aislamiento de red, credenciales por servicio y cifrado en tránsito.

| Control | Implementación |
| --- | --- |
| Autenticación | Argon2id para contraseñas. Sesión del servidor con cookie HttpOnly y SameSite Strict. Secure cuando el tráfico entra por HTTPS. |
| Autorización | Administración gestiona cuentas. Docentes operan sobre alumnos asignados. Alumnos y tutores solo reciben expedientes vinculados a su cuenta. |
| Recuperación | Administración verifica la identidad y entrega un código de 15 minutos por un canal privado. La base guarda un hash del código. |
| Red | NetworkPolicy de denegación por defecto. El gateway alcanza PHP-FPM y los servicios alcanzan PostgreSQL o las APIs de GCP requeridas. |
| Cifrado | TLS en el acceso público, PostgreSQL por TLS y cifrado en reposo administrado en el perfil cloud. El tráfico interno FastCGI usa red privada. |
| Secretos | En GKE, una identidad de carga por servicio accede solo al secreto de su dominio. En local se montan secretos de laboratorio. |
| IAM SQL | Roles distintos por servicio y políticas RLS sobre escrituras. La cuenta que inicializa la base queda fuera de las aplicaciones. |

En la demo configuramos el cliente para verificar el certificado del gateway. La conexión a PostgreSQL también verifica su certificado y el nombre del servidor. En el diseño para GCP, el balanceador entrega un certificado administrado y Cloud SQL exige cifrado. La segmentación protege los tramos internos hacia NGINX y PHP-FPM.

Conservamos la lectura entre dominios para las consultas del prototipo. Catálogo aún tiene permiso sobre la colección de usuarios porque ahí se actualiza la antigüedad docente. Separar credenciales y perfiles permitiría limitar mejor ese acceso. Dejamos las contraseñas fuera de los manifiestos y excluimos de las imágenes el JSON histórico y su respaldo.

En la demo comprobamos que la API exige una sesión, rechaza operaciones por rol y permite revocar sesiones. También revisamos los permisos de PostgreSQL y que los archivos de respaldo quedaran fuera del acceso web. La validación de IAM, Secret Manager y el perímetro de GCP corresponde al despliegue administrado.

<!-- page -->

# 6. Fase 6 · API REST y contenedores

Publicamos el contrato en /openapi.json. Para la API v1 usamos rutas por entidad y métodos HTTP según la operación. Conservamos las rutas que llama el panel y las conectamos a la persistencia distribuida con las mismas validaciones de sesión.

| Método y ruta | Función | Acceso |
| --- | --- | --- |
| POST /api/iniciar_sesion.php | Comprueba credenciales y entrega la cookie. | Público, con validación y bloqueo temporal de cuenta. |
| GET /api/v1/alumnos | Lista alumnos visibles al usuario con sesión. | Según rol y vínculos. |
| POST /api/v1/alumnos | Registra un alumno y devuelve 201. | Administración. |
| GET /api/v1/grupos | Lista o consulta grupos. | Usuarios con sesión. |
| POST /api/v1/grupos | Registra un grupo y devuelve 201. | Administración. |
| GET /api/v1/calificaciones | Obtiene las calificaciones visibles. | Según rol y vínculos. |
| PUT /api/v1/calificaciones | Guarda un lote por alumno y materia. | Administración o docente a cargo. |

Usamos los códigos HTTP para distinguir los resultados. El 401 indica que falta una sesión válida, el 403 indica que el rol carece del permiso y el router devuelve 503 cuando el almacenamiento está indisponible. Algunas validaciones del panel original todavía devuelven HTTP 200 con el resultado en el campo success.

Construimos una imagen PHP-FPM con el código de los dominios y otra de NGINX con HTML, CSS, JavaScript y OpenAPI. Cada Deployment de la API habilita las rutas de su propio dominio. Para Cloud Run planteamos ejecutar ambos contenedores en una misma instancia. Para GKE los separamos en Deployments.

Probamos el contrato y las imágenes en Kubernetes local. Dejamos los pasos de Cloud Run en la guía de Google Cloud, ya que ejecutar ese entorno en el proyecto requiere habilitar facturación.

<!-- page -->

# 7. Fase 7 · Microservicios y observabilidad

Usamos NGINX como puerta de entrada. Kubernetes ejecuta Identidad, Catálogo, Expedientes y Operaciones en Deployments separados y el gateway llega a PHP-FPM por la red interna. En el laboratorio PostgreSQL está detrás de un Service. Para Google Cloud planteamos acceder a Cloud SQL por su IP privada.

| Servicio | Rutas o módulos |
| --- | --- |
| Identidad | Inicio y cierre de sesión, cuentas, perfil y recuperación. |
| Catálogo | Grupos, materias, horarios, calendario, talleres y asignaciones docentes. |
| Expedientes | Calificaciones, asistencia, faltas, incidencias, justificantes e inscripciones. |
| Operaciones | Notificaciones, mantenimiento y eventos operativos. |

Con esa separación podemos actualizar, escalar y recuperar cada servicio de forma independiente. Seguimos trabajando en el mismo repositorio PHP y sobre una base compartida. Si cambiamos la estructura de los datos, tenemos que coordinar los dominios que los usan. Si PostgreSQL cae, se ven afectados los módulos que lo consultan.

**Qué registramos.** NGINX escribe el método, la ruta, el estado, la duración y la réplica de destino. PHP registra el servicio, la ruta, el resultado y los fallos internos sin incluir credenciales. De Kubernetes consultamos el estado de los pods, las réplicas deseadas y las métricas de CPU y memoria.

**Cómo investigamos un fallo.** Si aumenta la latencia, revisamos la CPU, las esperas en PostgreSQL y las conexiones. Ante un 503 revisamos el almacenamiento y ante un 502 revisamos la comunicación entre el gateway y la réplica. Usamos el nombre del pod que aparece en el registro para encontrar sus eventos.

Para GKE propusimos un Ingress con balanceo de capa 7, certificado administrado y Cloud Armor. Diseñamos el acceso a secretos con Workload Identity y Secret Manager. Cloud Logging y Cloud Monitoring reunirían las señales de los servicios, el balanceador y Kubernetes durante una ventana mensual.

<!-- page -->

# 8. Prueba de carga y recuperación

Hicimos la prueba local a través de NGINX con TLS. Antes de generar carga revisamos que OpenAPI estuviera disponible, que el servidor protegiera los archivos de datos y que la cookie tuviera los atributos esperados. Probamos la visibilidad de calificaciones por rol y dimos de alta y de baja un alumno ficticio para verificar la escritura.

**Procedimiento.** Iniciamos sesión como administración y enviamos lecturas simultáneas a /api/v1/grupos. Guardamos el código HTTP, la duración y el nombre del pod por petición. Alrededor de los ocho segundos retiramos un pod de Catálogo y mantuvimos la carga. Después esperamos al Deployment y comprobamos que apareciera un pod con un UID nuevo.

{{EVIDENCIA}}

**Resultados.** En esa ventana quedamos fuera de los tres umbrales que definimos en la Fase 2. Calculamos el p95 con las respuestas exitosas y usamos todas las solicitudes para la disponibilidad y la tasa de 5xx. Para evaluar el SLO completo necesitamos los datos de una ventana mensual.

**Qué probamos al retirar el pod.** PostgreSQL siguió disponible y conservó los datos. Observamos cómo respondieron las réplicas de Catálogo y cómo Kubernetes repuso el pod. Nuestro ensayo se limitó al fallo de un proceso de aplicación.

El primer ensayo se interrumpió cuando PostgreSQL se detuvo. Ajustamos el arranque y repetimos la prueba en un clúster limpio. En la segunda ejecución comprobamos el reemplazo y el escalamiento de dos a cuatro réplicas. Dejamos en el archivo de evidencia los códigos HTTP, los pods que respondieron y las muestras del HPA.

<!-- page -->

# 9. Estimación y costos reales

Ejecutamos la entrega en Kubernetes local con Docker Desktop y hardware propio. El costo en Google Cloud fue de **0.00 MXN**. La medición cubre los cargos de nube.

Para estimar cuánto costaría la arquitectura administrada elegimos Iowa (us-central1) y supusimos 730 horas al mes. Pasamos las tarifas de lista a pesos con el tipo de cambio de 19.9158 publicado por Banco de México en el DOF del 9 de diciembre de 2026 y redondeamos cada partida al centavo.

| Concepto | Supuesto | MXN/mes aproximados |
| --- | --- | ---: |
| Administración GKE zonal | 730 horas. El crédito de administración, si está disponible, cubre el cargo. | 0.00 |
| Dos nodos e2-medium | 730 horas por nodo. | 974.26 |
| Discos de nodos | 40 GB de disco estándar. | 31.87 |
| Cloud SQL PostgreSQL | 730 horas de instancia zonal. | 152.65 |
| Disco Cloud SQL SSD | 10 GB provisionados. | 33.86 |
| Balanceador | 730 horas de reglas de reenvío globales. | 363.46 |
| Cloud Armor Standard | Una política y una regla. | 119.49 |
| **Subtotal de referencia** | Con crédito de administración GKE. | **1,675.59** |

Sin el crédito de administración de GKE, estimamos **1,453.85 MXN** adicionales. El cálculo tampoco incluye los impuestos ni los cargos variables, como tráfico de salida, procesamiento del balanceador y respaldos. Dejamos los supuestos y las fuentes de tarifas en docs/costos.md.

El 9 de diciembre de 2026 configuramos una alerta mensual con objetivo de **0.00 MXN** y un umbral del 100 % sobre el gasto real. La cuenta está en MXN. La regla cubre los proyectos vinculados y usa los destinatarios de facturación existentes.

Dejamos el proyecto schoolhub-equipo9-sdk334 con la facturación deshabilitada para evitar cargos del despliegue. La alerta avisa cuando Google Cloud registra gasto en la cuenta. Por eso ejecutamos la demostración en el clúster local.

<!-- page -->

# 10. Conclusiones y contribuciones

Conservamos el panel escolar y pasamos la API de un archivo JSON a PostgreSQL en el despliegue distribuido. Kubernetes nos permitió ejecutar varias réplicas, dirigir el tráfico a los pods listos y ajustar la cantidad de réplicas por dominio. Con la API v1 y OpenAPI también pudimos comprobar el sistema directamente, sin pasar por el panel.

Vimos que Kubernetes repuso el pod que retiramos y que Catálogo siguió respondiendo, con errores durante la transición. La base de datos sigue siendo una dependencia común. Podemos repetir el ensayo en k3d con las imágenes del repositorio. Medir un mes de operación en GCP requiere un despliegue activo y un presupuesto autorizado.

**Uso de IA.** Usamos Codex para revisar la convocatoria, la presentación y el repositorio. Nos apoyamos en la herramienta para desarrollar cambios en PHP y Kubernetes, automatizar pruebas y preparar la documentación. Los resultados de carga vienen del archivo generado por el script. La estimación de costos parte de los supuestos indicados en este reporte.

## Contribuciones individuales

Consolidamos la versión final y sus entregables en GitHub desde la cuenta sdk334. Presentamos la propuesta de arquitectura y la entrega final como trabajo del Equipo 9.

| Integrante | Participación documentada |
| --- | --- |
| Paredes Martinez Jonathan Uriel | Carga inicial del prototipo escolar. El [commit b4ca335](https://github.com/sdk334/API-ESCOLAR-EQUIPO-9/commit/b4ca335) incorpora el panel y la API PHP. |
| Maldonado Romero Daniel | Integrante del Equipo 9. El informe no cuenta con un registro verificable de sus tareas individuales. |
| Rodriguez Flores Christopher Alejandro | Integrante del Equipo 9. El informe no cuenta con un registro verificable de sus tareas individuales. |

**Material que consultamos.** Usamos la convocatoria y la rúbrica de ESCOM-IPN para el grupo 7CV1, nuestra presentación de Fase 1 y las guías de Google Cloud sobre GKE, Secret Manager, presupuestos y tarifas. La arquitectura, el procedimiento de despliegue y el contrato de la API están en el repositorio.

<!-- page -->

# Anexo A · Proyecto y facturación

Tomamos estas capturas de Google Cloud el 10 de diciembre de 2026. Dejamos la facturación deshabilitada en el proyecto SchoolHub Equipo 9 y configuramos la alerta en la cuenta que opera en pesos mexicanos.

![Figura A.1. Así aparece el proyecto SchoolHub Equipo 9 en la consola de Google Cloud.](capturas-gcp/01-proyecto.jpg)

![Figura A.2. Comprobamos que la facturación del proyecto estaba inhabilitada.](capturas-gcp/02-facturacion.jpg)

![Figura A.3. Configuramos el presupuesto «Aviso de primer cargo | SchoolHub» en modo Solo alertas.](capturas-gcp/03-definicion.jpg)

<!-- page -->

# Anexo B · Alcance del presupuesto

Configuramos la alerta para que se restablezca al inicio de cada mes y revise todos los servicios de los proyectos vinculados a la cuenta.

![Figura B.1. Elegimos un periodo mensual para la alerta.](capturas-gcp/07-periodo.jpg)

![Figura B.2. En esta pantalla se ve el alcance por proyectos y servicios y cómo se toman en cuenta los créditos y ahorros.](capturas-gcp/04-alcance.jpg)

<!-- page -->

# Anexo C · Importe y notificaciones

Fijamos un objetivo de 0.00 MXN y un umbral del 100 % sobre el gasto real. Conservamos como destinatarios a los administradores y usuarios de facturación. La demo corre en nuestro clúster local.

![Figura C.1. Fijamos en cero el importe objetivo del presupuesto.](capturas-gcp/05-importe.jpg)

![Figura C.2. Configuramos el umbral del 100 % del gasto real y habilitamos los avisos por correo.](capturas-gcp/06-avisos.jpg)

<!-- page -->

# Anexo D · Kubernetes en ejecución

El 10 de diciembre de 2026 consultamos los nodos y los pods de nuestro clúster local k3d schoolhub-demo. En las capturas incluimos la salida de kubectl para el clúster y el espacio de nombres schoolhub.

![Figura D.1. Al consultar los nodos vimos que el de control y el de trabajo estaban en estado Ready.](capturas-schoolhub/k8s-01-nodos.jpg)

![Figura D.2. Vimos once pods en Running sin reinicios y el Job de inicialización en Completed. Los dos HPA estaban configurados entre 2 y 4 réplicas.](capturas-schoolhub/k8s-02-pods.jpg)

<!-- page -->

# Anexo E · Acceso a SchoolHub

Recorrimos SchoolHub con cuentas y datos de demostración en Kubernetes. Capturamos los formularios antes de guardar para explicar cómo se realizan las operaciones de cada rol.

![Figura E.1. En el inicio de sesión se puede usar el identificador o el correo y la contraseña. Al entrar, el menú cambia según el rol.](capturas-schoolhub/app-00-acceso.jpg)

![Figura E.2. Para recuperar el acceso, el formulario pide el identificador, un código que emite administración y la nueva contraseña.](capturas-schoolhub/app-01-recuperacion.jpg)

<!-- page -->

# Anexo E · Administración · Inicio y usuarios

![Figura E.3. Al entrar como administración vimos los conteos de estudiantes y docentes y si estaban abiertos los periodos de inscripción.](capturas-schoolhub/admin-01-inicio.jpg)

![Figura E.4. Desde Usuarios, administración puede encontrar cuentas, consultar su estado, tramitar bajas y emitir códigos de recuperación.](capturas-schoolhub/admin-02-usuarios.jpg)

<!-- page -->

# Anexo E · Administración · Grupos y materias

![Figura E.5. En Grupos revisamos cómo aparecen organizados los grupos registrados.](capturas-schoolhub/admin-03-grupos.jpg)

![Figura E.6. En Materias se consulta el catálogo con el nivel y los créditos de cada materia.](capturas-schoolhub/admin-04-materias.jpg)

<!-- page -->

# Anexo E · Administración · Asignación y vacantes

![Figura E.7. En esta pantalla, administración elige una materia y el docente que la impartirá.](capturas-schoolhub/admin-05-asignacion.jpg)

![Figura E.8. El filtro de Vacantes permite localizar las materias que aún no tienen docente asignado.](capturas-schoolhub/admin-06-vacantes.jpg)

<!-- page -->

# Anexo E · Administración · Talleres y preferencias

![Figura E.9. En Talleres y Optativas se puede consultar la oferta de actividades y materias optativas.](capturas-schoolhub/admin-07-talleres.jpg)

![Figura E.10. Las preferencias docentes quedan disponibles para que administración las consulte al planear las asignaciones.](capturas-schoolhub/admin-08-preferencias.jpg)

<!-- page -->

# Anexo E · Administración · Inscripción y reportes

![Figura E.11. Para inscribir materias desde administración, primero se selecciona al alumno.](capturas-schoolhub/admin-09-inscribir.jpg)

![Figura E.12. En Reportes revisamos los tipos de documentos que puede generar administración.](capturas-schoolhub/admin-10-reportes.jpg)

<!-- page -->

# Anexo E · Administración · Seguimiento escolar

![Figura E.13. En Incidencias se puede filtrar por estado. En la demo encontramos la lista vacía.](capturas-schoolhub/admin-11-incidencias.jpg)

![Figura E.14. Desde Justificantes, administración revisa las solicitudes de justificación de inasistencia.](capturas-schoolhub/admin-12-justificantes.jpg)

<!-- page -->

# Anexo E · Administración · Calendario y alta de alumno

![Figura E.15. El calendario permite gestionar festivos y periodos. También muestra la opción de importar el calendario de la SEP.](capturas-schoolhub/admin-14-calendario.jpg)

![Figura E.16. En la pestaña Alumno, el formulario de Inscripción Administrativa reúne sus datos de identidad y escolares.](capturas-schoolhub/admin-13-periodos.jpg)

<!-- page -->

# Anexo E · Administración · Alta de docente y tutor

![Figura E.17. En la pestaña Docente mostramos los campos para registrar al personal académico.](capturas-schoolhub/admin-17-alta-docente.jpg)

![Figura E.18. En la pestaña Tutor (Padre) mostramos el formulario que abre administración para registrar una cuenta de tutor.](capturas-schoolhub/admin-18-alta-tutor.jpg)

<!-- page -->

# Anexo E · Administración · Mantenimiento del sistema

![Figura E.19. En Mantenimiento se puede revisar el estado, consultar los registros, crear un respaldo y ejecutar el Health Check.](capturas-schoolhub/admin-15-mantenimiento.jpg)

![Figura E.20. Ejecutamos el Health Check desde el panel en Kubernetes. Consultó la tabla de colecciones en PostgreSQL. Las dos réplicas de Operaciones devolvieron HTTP 200 con todas las comprobaciones aprobadas.](capturas-schoolhub/admin-16-health.jpg)

<!-- page -->

# Anexo E · Docente · Inicio y grupos

![Figura E.21. Entramos como docente y vimos el panel de inicio con el menú de tareas de ese rol.](capturas-schoolhub/docente-01-inicio.jpg)

![Figura E.22. En Mis Grupos consultamos los grupos que aparecen para la cuenta docente.](capturas-schoolhub/docente-02-grupos.jpg)

<!-- page -->

# Anexo E · Docente · Asistencia

![Figura E.23. Antes de pasar lista, el docente elige el grupo y la fecha.](capturas-schoolhub/docente-03-asistencia.jpg)

![Figura E.24. Seleccionamos el grupo 1A y vimos la lista de estudiantes para registrar la asistencia.](capturas-schoolhub/docente-06-lista.jpg)

<!-- page -->

# Anexo E · Docente · Evaluación e incidencias

![Figura E.25. El docente puede capturar las calificaciones de tres parciales y consultar su promedio.](capturas-schoolhub/docente-04-calificaciones.jpg)

![Figura E.26. El formulario permite al docente preparar el registro de una incidencia vinculada a un alumno.](capturas-schoolhub/docente-05-incidencias.jpg)

<!-- page -->

# Anexo E · Alumno · Inicio y horario

![Figura E.27. Al entrar como alumno, vimos el acceso rápido al horario y al calendario.](capturas-schoolhub/alumno-01-inicio.jpg)

![Figura E.28. El horario organiza los espacios de clase por día y hora.](capturas-schoolhub/alumno-02-horario.jpg)

<!-- page -->

# Anexo E · Alumno · Materias y calificaciones

![Figura E.29. En Materias, el alumno puede consultar qué materias tiene inscritas.](capturas-schoolhub/alumno-03-materias.jpg)

![Figura E.30. En Calificaciones, el alumno revisa sus evaluaciones y promedios disponibles.](capturas-schoolhub/alumno-04-calificaciones.jpg)

<!-- page -->

# Anexo E · Alumno · Justificantes e inscripción

![Figura E.31. Para justificar una falta, el alumno puede completar la solicitud y adjuntar un comprobante si lo tiene.](capturas-schoolhub/alumno-05-justificante.jpg)

![Figura E.32. En Inscribir Materias, el alumno encuentra las opciones de inscripción que le corresponden.](capturas-schoolhub/alumno-06-inscribir.jpg)

<!-- page -->

# Anexo E · Alumno · Perfil

![Figura E.33. En Mi Perfil, el alumno consulta sus datos académicos y puede editar su información de contacto.](capturas-schoolhub/alumno-07-perfil.jpg)

<!-- page -->

# Anexo E · Tutor · Inicio y estudiantes

![Figura E.34. Entramos con la cuenta de tutor y abrimos la consulta de estudiantes vinculados.](capturas-schoolhub/tutor-01-inicio.jpg)

![Figura E.35. En la demo encontramos un estudiante universitario vinculado. La vista mostró la regla RN-6, que en ese nivel limita el papel del tutor al contacto de emergencia.](capturas-schoolhub/tutor-02-estudiantes.jpg)
