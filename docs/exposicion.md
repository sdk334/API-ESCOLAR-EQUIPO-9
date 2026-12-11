# Guion de exposición de SchoolHub · 12 minutos

**Instituto Politécnico Nacional · Escuela Superior de Cómputo**

Sistemas Distribuidos · Grupo 7CV1 · Equipo 9

Profesor Rodrigo Ojeda Santillan

**Integrantes**

- Paredes Martinez Jonathan Uriel
- Maldonado Romero Daniel
- Rodriguez Flores Christopher Alejandro

## 1. SchoolHub · 0:00–0:30

Buenos días. Somos el Equipo 9 y nuestro proyecto es SchoolHub. Lo usamos para llevar el control de alumnos, grupos, asistencias y calificaciones. Partimos del panel que ya teníamos y adaptamos su API para que pudiera funcionar con varias réplicas.

## 2. El panel que conservamos · 0:30–1:00

*Señalen el menú de la izquierda y los indicadores del inicio.*

Esta es la pantalla que vimos al entrar como administración. A la izquierda están las opciones para gestionar cuentas, grupos y materias. En el centro aparecen los conteos de alumnos y docentes y el estado de los periodos de inscripción. El menú cambia cuando entra un docente, un alumno o un tutor. Conservamos este panel y cambiamos cómo lo atiende la API.

## 3. De dónde partimos · 1:00–2:05

El panel ya nos funcionaba con PHP y un archivo JSON. El problema aparece si, por ejemplo, dos docentes guardan calificaciones casi al mismo tiempo. Los dos pueden leer la misma versión del archivo. Si cada petición guarda el documento completo, la última puede sobrescribir lo que guardó la primera. Además, si ese servidor se reiniciaba, todos los módulos quedaban fuera.

En la primera fase propusimos Google Cloud. Elegimos Cloud Run para la fase de contenedores, Cloud SQL para los datos y Firestore para las sesiones. Para la arquitectura final planteamos GKE. La implementación que van a ver corre en Kubernetes local y usa PostgreSQL.

También definimos cómo íbamos a medir el servicio. Nuestra meta mensual fue que al menos el 99.9 % de las solicitudes elegibles funcionara y que menos del 0.5 % devolviera un error 5xx. Para medir el tiempo usamos el p95. La meta fue que al menos 95 de cada 100 respuestas exitosas tardaran menos de 300 milisegundos. Estas son las metas que usamos para interpretar la prueba al final.

## 4. Cómo compartimos los datos · 2:05–3:25

*Sigan el diagrama de la diapositiva con una consulta de grupos.*

Cuando pedimos la lista de grupos, el navegador se conecta por HTTPS a NGINX. El gateway envía la petición al Service de Catálogo y Kubernetes la entrega a uno de los pods listos. Ese pod ejecuta PHP y consulta PostgreSQL. Si la siguiente petición llega a otro pod, puede consultar los mismos datos confirmados.

Organizamos las colecciones en cuatro particiones, una para Identidad, otra para Catálogo, otra para Expedientes y otra para Operaciones. Usamos JSONB para conservar la estructura que ya manejaban nuestros módulos PHP. Al guardar un cambio, abrimos una transacción y usamos un bloqueo para que dos operaciones de lectura y escritura sobre las colecciones no se estorben. El bloqueo evita perder actualizaciones, aunque también limita cuántas escrituras podemos atender al mismo tiempo.

En el clúster configuramos dos réplicas de base para Catálogo y Expedientes. Con el HPA pueden llegar hasta cuatro según el uso de CPU. Las comprobaciones de disponibilidad permiten que el Service envíe tráfico a los pods que ya pueden responder.

## 5. Cómo protegimos el acceso · 3:25–4:40

Los permisos los revisamos en el servidor. Por ejemplo, un alumno puede consultar sus propias calificaciones, un docente puede registrar las de los grupos que tiene asignados y solo administración puede abrir Mantenimiento. También comprobamos que una petición sin sesión reciba un 401 y que una cuenta de alumno reciba un 403 si intenta consultar el diagnóstico administrativo.

Para las contraseñas usamos Argon2id y guardamos la sesión del lado del servidor. Si alguien pierde el acceso, administración verifica la identidad y entrega un código de duración limitada. En la demo usamos TLS entre el cliente y el gateway y para la conexión a PostgreSQL. Con NetworkPolicy limitamos qué servicios se pueden comunicar entre sí. En la base asignamos cuentas por servicio y restringimos las escrituras según el dominio. Para GKE propusimos identidades de carga y Secret Manager para entregar esas credenciales.

## 6. Así quedó nuestra API · 4:40–5:40

*Muestren `/openapi.json` si ya está abierto.*

Conservamos el panel y separamos la API en cuatro servicios. Identidad maneja las cuentas y el inicio de sesión. Catálogo atiende grupos, materias y horarios. Expedientes concentra la información académica. Operaciones se encarga de mantenimiento y notificaciones. Cada servicio tiene su propio Deployment, así que podemos sustituir los pods de uno por separado.

En OpenAPI dejamos documentados los recursos de alumnos, grupos y calificaciones. Cuando seguimos una petición, el registro del gateway nos dice qué ruta recibió, cuánto tardó y qué pod la atendió.

## 7. Cómo revisamos PostgreSQL · 5:40–6:15

*Señalen el botón Health Check y el mensaje en la parte inferior derecha.*

Entramos a Mantenimiento como administración y presionamos **Health Check**. Apareció «Sistema saludable · PostgreSQL disponible». Ese mensaje sale después de que Operaciones hace una consulta de solo lectura a la tabla de colecciones de PostgreSQL. También comprobamos por la API que las dos réplicas de Operaciones devolvieran HTTP 200 con todas las comprobaciones aprobadas.

## 8. Los nodos de nuestro clúster · 6:15–6:40

*Señalen las dos filas y la columna STATUS.*

Aquí ejecutamos `kubectl get nodes` en nuestro clúster local de k3d. La primera fila es el nodo de trabajo y la segunda es el plano de control. Los dos aparecen en `Ready`, así que Kubernetes los reportó disponibles al momento de la captura.

## 9. Los pods que vimos en ejecución · 6:40–7:15

*Señalen las columnas READY, STATUS y RESTARTS. Después indiquen la fila de seed y los HPA al pie de la captura.*

En el espacio de nombres `schoolhub` vimos 11 pods en `Running`, todos con `1/1` y cero reinicios. El pod `seed` aparece en `Completed` porque su trabajo era cargar los datos de demostración y ya terminó. Abajo se ven los dos HPA, uno para Catálogo y otro para Expedientes, configurados para solicitar entre dos y cuatro réplicas.

## 10. Qué vimos al retirar un pod · 7:15–10:40

*Usen el clúster local de demostración. Dejen el reenvío HTTPS abierto conforme al README y preparen dos consolas desde la raíz del repositorio.*

En la primera consola, dejen visible el estado de los pods de Catálogo.

```powershell
$state = Join-Path $env:LOCALAPPDATA 'SchoolHub/Demo'
kubectl --kubeconfig "$state/kubeconfig" -n schoolhub get pods -l app=catalogo -w
```

En la segunda, inicien la prueba.

```powershell
$state = Join-Path $env:LOCALAPPDATA 'SchoolHub/Demo'
$env:NODE_EXTRA_CA_CERTS = "$state/gateway.crt"
node scripts/verificar.mjs
```

Primero, el script verifica el acceso por rol. Después manda lecturas a Catálogo con 24 clientes durante 70 segundos. Alrededor de los ocho segundos quita uno de sus pods y sigue mandando peticiones. En la otra consola podemos ver cuál termina y con qué nombre aparece el reemplazo. Al cerrar la prueba podemos consultar el HPA para ver cuántas réplicas pide.

*Mientras corre, señalen un pod en terminación y el inicio de su reemplazo. Para comentar los resultados, usen la corrida registrada en el informe. Si falla la demo en vivo, retomen las capturas de las diapositivas 7 a 9 y muestren los resultados de la página 9 del reporte.*

En la corrida que dejamos en el reporte enviamos 3,027 peticiones y 3,009 respondieron con HTTP 200. Las otras 18 devolvieron un 502. Eso nos dio 99.41 % de disponibilidad y un p95 de 909.3 milisegundos. Kubernetes repuso el pod y Catálogo pasó de dos a cuatro réplicas. En esa ventana quedamos fuera de los tres objetivos de rendimiento. Lo que pudimos observar en estos 70 segundos fue la recuperación del servicio durante el fallo de una réplica. Para medir el SLO completo necesitamos observar el sistema durante un mes.

## 11. Cuánto gastamos y qué falta · 10:40–12:00

En cargos de Google Cloud, la demo nos costó cero pesos mexicanos porque la corrimos localmente. Dejamos deshabilitada la facturación del proyecto y configuramos una alerta de gasto real en la cuenta. Para el escenario administrado estimamos 1,675.59 pesos mexicanos al mes con el crédito de administración de GKE, antes de cargos variables.

Con SchoolHub logramos conservar el panel, compartir datos entre varias réplicas y comprobar qué ocurre si perdemos un pod en plena carga. El siguiente reto sería probar qué hacemos si se pierde la base de datos y medir el servicio durante un mes. En el reporte dejamos el diseño, las mediciones y las capturas de Kubernetes y del panel para que se pueda revisar o repetir la prueba. Gracias.

## Preguntas individuales

- ¿Qué evita que dos pods sobrescriban cambios de la misma colección?
- ¿Qué pasa con una sesión que llega a otra réplica?
- ¿Por qué hay más de un pod disponible durante la prueba?
- ¿Cómo se comprueba un SLO mensual y qué miden los 5xx?
- ¿Qué datos y procesos comparten una única base de datos?
- ¿Qué roles tienen acceso al secreto de cada servicio?

