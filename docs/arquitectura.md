# Arquitectura y decisiones del Equipo 9

Los diagramas representan el estado objetivo de cada fase. La presentación del equipo documenta el diseño inicial. Los manifiestos y la evidencia identifican qué se reprodujo en el clúster local.

## F1 · Modelo de servicio y despliegue

```mermaid
flowchart LR
    A[Cliente HTTPS] --> B[Cloud Armor y balanceador L7]
    B --> C[Cloud Run / PHP]
    C --> D[VPC y Cloud SQL privado]
    C --> F[Firestore para sesiones]
    S[Secret Manager e IAM] --> C
    C --> M[Cloud Monitoring y Logging]
```

GCP permite usar contenedores PHP como PaaS y bases administradas como DBaaS sobre nube pública. Cloud Run permite reducir instancias a cero durante inactividad y quedó como opción de despliegue para el checkpoint F6. La arquitectura administrada propone GKE. Probamos los contenedores y presentamos la demo en Kubernetes local con k3d.

## F2 · SLO y presupuesto de error

```mermaid
flowchart LR
    A[Solicitudes elegibles] --> L[Balanceador y logs HTTP]
    L --> Q[Éxito, duración y HTTP 5xx]
    Q --> M[Ventana de 30 días]
    M --> R[Alertas y revisión del equipo]
```

| Indicador | Cálculo | SLO |
| --- | --- | --- |
| Disponibilidad | Respuestas exitosas / solicitudes elegibles. Incluye fallos de transporte e indisponibilidad de backend. Excluye 4xx esperados de clientes. | ≥99.9 % al mes |
| Latencia | Percentil 95 de duración de respuestas exitosas elegibles. | <300 ms al mes |
| Errores de servidor | HTTP 500–599 / solicitudes elegibles. Medir por separado los fallos de transporte. | <0.5 % al mes |

La disponibilidad consume como máximo una solicitud fallida de cada mil. Como equivalencia temporal ante una interrupción uniforme, son 43.2 minutos de un mes de 30 días. El 99.95 % de referencia que menciona la presentación corresponde al proveedor en su diseño inicial. La disponibilidad del servicio completo se mide de extremo a extremo. La prueba breve produce una muestra del clúster local.

## F3 · Particiones y estado

```mermaid
flowchart LR
    P[PHP + PDO] --> Q[(PostgreSQL)]
    Q --> I[users]
    Q --> C[Catálogo y configuración]
    Q --> E[Expedientes]
    Q --> O[Notificaciones y logs]
    P --> F[Sesiones compartidas]
```

Partición LIST de PostgreSQL por colección con cuatro particiones físicas. El PVC conserva datos localmente. Cloud SQL usa almacenamiento administrado en GCP. Las sesiones viven en PostgreSQL para el laboratorio y en Firestore para GCP.

Cada modificación heredada consiste en leer colecciones, validar, modificar y persistir. El adaptador abre una transacción, adquiere un bloqueo asesor y solo actualiza colecciones cambiadas. Esto evita escrituras perdidas y conserva el comportamiento del prototipo. El bloqueo global limita la concurrencia de escrituras, incluso entre dominios. Un paso posterior sería guardar registros independientes y bloquear por entidad.

## F4 · Balanceo y elasticidad

```mermaid
flowchart LR
    A[Cliente] --> N[NGINX]
    N --> S[Service catálogo]
    S --> P1[Pod PHP 1]
    S --> P2[Pod PHP 2]
    S --> P3[Pods adicionales]
    M[Metrics Server] --> H[HPA por CPU]
    H --> S
```

Los Services atienden pods listos. El HPA de catálogo y expedientes conserva de 2 a 4 réplicas con meta de 60 % de la CPU solicitada. Los demás componentes tienen dos réplicas y los pods se distribuyen entre nodos cuando es posible. El estado queda en la base y las sesiones no dependen de la réplica que las creó.

## F5 · Seguridad y segmentación

```mermaid
flowchart LR
    B[Cliente] -->|TLS| G[Entrada HTTPS]
    G --> N[NGINX]
    N -->|FastCGI en red privada| P[PHP sin privilegios]
    P -->|PostgreSQL por TLS| D[(Datos)]
    P -->|WIF y HTTPS| S[Secret Manager / Firestore]
    D --> R[Roles SQL y políticas RLS]
```

- En Kubernetes, políticas de red deniegan entrada y salida por defecto. Las excepciones permiten DNS, gateway, PostgreSQL y las APIs requeridas en GCP.
- Las cuentas de servicio de dominio leen solo su secreto. Los pods no montan tokens de Kubernetes. Los roles SQL no son propietarios y la escritura tiene alcance por colección. Catálogo conserva acceso de escritura a `users` para la función administrativa de antigüedad docente. Los procesos comparten lectura de colecciones para mantener la compatibilidad.
- Las contraseñas se guardan con Argon2id y los tokens con SHA-256. La cookie de sesión usa HttpOnly, Secure y SameSite Strict en Kubernetes. Los alumnos y tutores reciben expedientes vinculados a su cuenta y los docentes ven expedientes de sus grupos. El código de recuperación se emite desde una cuenta administrativa y vence en 15 minutos.
- El laboratorio valida el certificado de PostgreSQL y el del gateway. GCP termina TLS en el balanceador y exige cifrado en Cloud SQL. El tramo del balanceador hacia NGINX y el FastCGI interno usan red privada y políticas de acceso. Los volúmenes del proveedor tienen cifrado en reposo administrado.

## F6 · REST y contenedores

```mermaid
flowchart LR
    T[Panel / cliente HTTP] --> N[Contenedor NGINX]
    N --> R[API REST PHP-FPM]
    N --> A[OpenAPI JSON]
    R --> Q[(Cloud SQL)]
    R --> F[(Firestore)]
```

`/api/v1/alumnos`, `/api/v1/grupos` y `/api/v1/calificaciones` exponen los recursos centrales. Las rutas `*.php` conservan el panel. El checkpoint Cloud Run empaqueta NGINX y PHP-FPM en el mismo servicio. La fase final reutiliza las imágenes y cambia el enrutamiento hacia servicios independientes.

## F7 · Arquitectura final

```mermaid
flowchart LR
    A[Panel y clientes HTTP] --> B[Cloud Armor + HTTPS LB]
    B --> N[NGINX / puerta de entrada]
    N --> I[Identidad]
    N --> C[Catálogo / HPA]
    N --> E[Expedientes / HPA]
    N --> O[Operaciones]
    I & C & E & O --> Q[(Cloud SQL privado)]
    I & C & E & O --> F[(Firestore sesiones)]
    N & I & C & E & O --> M[Cloud Logging y Monitoring]
```

En k3d se sustituyen los servicios administrados por el gateway TLS, PostgreSQL local con PVC, Metrics Server y logs de Kubernetes. La demo falla una réplica de catálogo y observa continuidad y reemplazo. La base del laboratorio tiene una sola réplica. El nivel zonal de Cloud SQL también es un punto de fallo ante la pérdida de la zona. Una réplica de lectura o Cloud SQL regional es una ampliación operativa con costo distinto.

