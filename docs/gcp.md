# Despliegue en Google Cloud

## Perfil operativo · 0.00 MXN

El proyecto de Google Cloud es `schoolhub-equipo9-sdk334` (SchoolHub Equipo 9). Se verificó que su facturación está deshabilitada. El proyecto agrupa la referencia de nube y la entrega con gasto cero se ejecuta en [Kubernetes local](../README.md). El 9 de diciembre de 2026 se verificó en la cuenta de facturación la alerta mensual «Aviso de primer cargo | SchoolHub». Su objetivo es 0.00 MXN, con 100 % de gasto real y notificación por correo a los destinatarios de facturación existentes. La moneda de la cuenta se verificó como MXN. Una alerta mide el gasto reportado y no impide el consumo. [Presupuestos y alertas](https://cloud.google.com/billing/docs/how-to/budgets).

## 1. Perfil administrado de referencia

Las secciones siguientes describen la arquitectura de la rúbrica con servicios que pueden generar cargos. El perfil con gasto cero queda operativo sin aprovisionar esos servicios. Las tarifas y supuestos en pesos mexicanos están en [costos](costos.md).

Con un presupuesto de operación autorizado por separado, se requiere Bash, gcloud, kubectl, Docker, Node.js 20+, psql, un proyecto de GCP facturable y un dominio. Los generadores de Cloud Run y GKE requieren que la variable SCHOOLHUB_ALLOW_BILLABLE_PROJECT coincida con el proyecto elegido.

```bash
export SCHOOLHUB_PROJECT='ID_DEL_PROYECTO_AUTORIZADO'
export SCHOOLHUB_DOMAIN='schoolhub.tu-dominio.mx'
export REGION=us-central1 ZONE=us-central1-a
gcloud billing projects describe "$SCHOOLHUB_PROJECT"
```



## 2. Red privada, datos e imágenes

```bash
if [[ -z "$SCHOOLHUB_PROJECT" || "$SCHOOLHUB_ALLOW_BILLABLE_PROJECT" != "$SCHOOLHUB_PROJECT" ]]; then
  echo "Perfil de gasto cero: se omite el aprovisionamiento de Google Cloud." >&2
  exit 1
fi

gcloud services enable artifactregistry.googleapis.com compute.googleapis.com container.googleapis.com \
  sqladmin.googleapis.com servicenetworking.googleapis.com secretmanager.googleapis.com \
  firestore.googleapis.com run.googleapis.com dns.googleapis.com logging.googleapis.com monitoring.googleapis.com
gcloud compute networks create schoolhub --subnet-mode=custom
gcloud compute networks subnets create schoolhub --network=schoolhub --region="$REGION" \
  --range=10.30.0.0/24 --secondary-range=pods=10.32.0.0/16,services=10.33.0.0/20 \
  --enable-private-ip-google-access
gcloud compute addresses create schoolhub-sql-range --global --purpose=VPC_PEERING \
  --prefix-length=24 --network=schoolhub
gcloud services vpc-peerings connect --service=servicenetworking.googleapis.com \
  --network=schoolhub --ranges=schoolhub-sql-range
gcloud sql instances create schoolhub-sql --database-version=POSTGRES_16 --edition=ENTERPRISE \
  --tier=db-f1-micro --region="$REGION" --availability-type=zonal --network=schoolhub \
  --no-assign-ip --storage-size=10GB --ssl-mode=ENCRYPTED_ONLY
gcloud sql databases create schoolhub --instance=schoolhub-sql
export SCHOOLHUB_DB_HOST="$(gcloud sql instances describe schoolhub-sql \
  --format='value(ipAddresses[0].ipAddress)')"
export SCHOOLHUB_FIRESTORE_DATABASE=schoolhub-sessions
gcloud firestore databases create --database="$SCHOOLHUB_FIRESTORE_DATABASE" \
  --location="$REGION" --type=firestore-native
gcloud firestore fields ttls update expiresAt --collection-group=schoolhub_sessions \
  --database="$SCHOOLHUB_FIRESTORE_DATABASE" --enable-ttl
gcloud dns managed-zones create schoolhub-googleapis --dns-name=googleapis.com. \
  --description='Private Google Access para API de Google' --visibility=private --networks=schoolhub
gcloud dns record-sets create private.googleapis.com. --zone=schoolhub-googleapis \
  --type=A --ttl=300 --rrdatas=199.36.153.8,199.36.153.9,199.36.153.10,199.36.153.11
gcloud dns record-sets create '*.googleapis.com.' --zone=schoolhub-googleapis \
  --type=CNAME --ttl=300 --rrdatas=private.googleapis.com.
gcloud artifacts repositories create schoolhub --repository-format=docker --location="$REGION"
gcloud auth configure-docker "$REGION-docker.pkg.dev"
export SCHOOLHUB_IMAGE_ROOT="$REGION-docker.pkg.dev/$SCHOOLHUB_PROJECT/schoolhub/"
export SCHOOLHUB_TAG="$(git rev-parse --short HEAD)-demo"
for image in api gateway; do
  docker build --platform linux/amd64 --target "$image" -t "${SCHOOLHUB_IMAGE_ROOT}schoolhub-$image:$SCHOOLHUB_TAG" .
  docker push "${SCHOOLHUB_IMAGE_ROOT}schoolhub-$image:$SCHOOLHUB_TAG"
done
```

Desde una estación administrativa conectada a la VPC, establece la contraseña del usuario `postgres` en Cloud SQL. Genera cinco contraseñas aleatorias distintas con `openssl rand -hex 32`, almacénalas en ficheros privados temporales sin salto de línea y crea sus secretos. Conserva los nombres para hacer corresponder los permisos y los roles SQL.

```bash
umask 077
secrets_dir="$(mktemp -d)"
for name in identidad catalogo expedientes operaciones cloudrun; do
  printf '%s' "$(openssl rand -hex 32)" > "$secrets_dir/$name"
  gcloud secrets create "schoolhub-$name" --replication-policy=automatic --data-file="$secrets_dir/$name"
done
```

En una consola `psql` (usuario `postgres`, base `schoolhub`, IP privada, `sslmode=require`) asigna las variables desde los ficheros privados y carga el esquema. `\getenv` evita poner contraseñas en argumentos o en el historial de psql:

```bash
export PW_IDENTIDAD="$(cat "$secrets_dir/identidad")" PW_CATALOGO="$(cat "$secrets_dir/catalogo")"
export PW_EXPEDIENTES="$(cat "$secrets_dir/expedientes")" PW_OPERACIONES="$(cat "$secrets_dir/operaciones")"
export PW_CLOUDRUN="$(cat "$secrets_dir/cloudrun")"
psql "host=$SCHOOLHUB_DB_HOST dbname=schoolhub user=postgres sslmode=require" -W <<'SQL'
\getenv identidad PW_IDENTIDAD
\getenv catalogo PW_CATALOGO
\getenv expedientes PW_EXPEDIENTES
\getenv operaciones PW_OPERACIONES
\getenv cloudrun PW_CLOUDRUN
\i deploy/postgres/schema.sql
SQL
unset PW_IDENTIDAD PW_CATALOGO PW_EXPEDIENTES PW_OPERACIONES PW_CLOUDRUN
```

Elimina los ficheros temporales de contraseñas cuando termine la inicialización. Conserva el acceso administrativo por separado. Para cargar los registros ficticios desde la misma estación, usa `deploy/php/seed.php` con PHP 8.1+, PDO PostgreSQL y Argon2id. Configura `DB_HOST`, `DB_SSLMODE=require`, `DB_USER=postgres`, `DB_PASSWORD` y un `DEMO_PASSWORD` aleatorio de 12 o más caracteres en la sesión de administración. Ejecuta `php deploy/php/seed.php` desde el repositorio. En el contenedor se ejecuta como `php /srv/schoolhub/seed.php`. El script omite la carga si encuentra usuarios.

## 3. Checkpoint de API en Cloud Run

```bash
PROJECT_NUMBER="$(gcloud projects describe "$SCHOOLHUB_PROJECT" --format='value(projectNumber)')"
RUN_SA="schoolhub-cloudrun@$SCHOOLHUB_PROJECT.iam.gserviceaccount.com"
DB_CONDITION="expression=resource.name == 'projects/$SCHOOLHUB_PROJECT/databases/$SCHOOLHUB_FIRESTORE_DATABASE',title=SchoolHubSessions"
gcloud iam service-accounts create schoolhub-cloudrun
gcloud secrets add-iam-policy-binding schoolhub-cloudrun --member="serviceAccount:$RUN_SA" \
  --role=roles/secretmanager.secretAccessor
gcloud projects add-iam-policy-binding "$SCHOOLHUB_PROJECT" --member="serviceAccount:$RUN_SA" \
  --role=roles/datastore.user --condition="$DB_CONDITION"
node deploy/cloud-run.mjs > /tmp/schoolhub-cloudrun.json
gcloud run services replace /tmp/schoolhub-cloudrun.json --region="$REGION"
gcloud run services describe schoolhub-f6 --region="$REGION" --format='value(status.url)'
gcloud run services proxy schoolhub-f6 --region="$REGION" --port=8080
```

El checkpoint usa salida directa a la VPC para alcanzar Cloud SQL. Esta opción conserva el acceso privado previsto en Fase 1 sin administrar un conector separado. El checkpoint solicita autenticación de Cloud Run. Usa una identidad con `roles/run.invoker` y el proxy para acceder al panel. La autorización interna sigue usando las cuentas de SchoolHub.

## 4. Final en GKE

```bash
NODE_SA="schoolhub-nodes@$SCHOOLHUB_PROJECT.iam.gserviceaccount.com"
gcloud iam service-accounts create schoolhub-nodes
gcloud projects add-iam-policy-binding "$SCHOOLHUB_PROJECT" --member="serviceAccount:$NODE_SA" \
  --role=roles/container.defaultNodeServiceAccount --condition=None
gcloud artifacts repositories add-iam-policy-binding schoolhub --location="$REGION" \
  --member="serviceAccount:$NODE_SA" --role=roles/artifactregistry.reader
gcloud container clusters create schoolhub --zone="$ZONE" --network=schoolhub --subnetwork=schoolhub \
  --enable-ip-alias --cluster-secondary-range-name=pods --services-secondary-range-name=services \
  --enable-dataplane-v2 --enable-private-nodes --workload-pool="$SCHOOLHUB_PROJECT.svc.id.goog" \
  --enable-secret-manager --service-account="$NODE_SA" --scopes=cloud-platform \
  --machine-type=e2-medium --disk-type=pd-standard --disk-size=20 --num-nodes=2 \
  --enable-autoscaling --min-nodes=2 --max-nodes=3 --logging=SYSTEM,WORKLOAD --monitoring=SYSTEM
gcloud container clusters get-credentials schoolhub --zone="$ZONE"
export SCHOOLHUB_DNS_IP="$(kubectl -n kube-system get svc kube-dns -o jsonpath='{.spec.clusterIP}')"
export SCHOOLHUB_TARGET=gke SCHOOLHUB_FIRESTORE_PROJECT="$SCHOOLHUB_PROJECT"

for domain in identidad catalogo expedientes operaciones; do
  principal="principal://iam.googleapis.com/projects/$PROJECT_NUMBER/locations/global/workloadIdentityPools/$SCHOOLHUB_PROJECT.svc.id.goog/subject/ns/schoolhub/sa/$domain"
  gcloud secrets add-iam-policy-binding "schoolhub-$domain" --member="$principal" --role=roles/secretmanager.secretAccessor
  gcloud projects add-iam-policy-binding "$SCHOOLHUB_PROJECT" --member="$principal" \
    --role=roles/datastore.user --condition="$DB_CONDITION"
done
node deploy/kubernetes.mjs | kubectl apply -f -
gcloud compute addresses create schoolhub-edge --global
gcloud compute ssl-policies create schoolhub-tls --profile=RESTRICTED --min-tls-version=1.3
gcloud compute security-policies create schoolhub-waf
gcloud compute security-policies rules create 1000 --security-policy=schoolhub-waf \
  --expression="evaluatePreconfiguredWaf('sqli-v33-stable')" --action=deny-403
sed "s/SCHOOLHUB_DOMAIN/$SCHOOLHUB_DOMAIN/g" deploy/gke/ingress.yaml | kubectl apply -f -
gcloud compute addresses describe schoolhub-edge --global --format='value(address)'
kubectl -n schoolhub get ingress,managedcertificate,deploy,pods,hpa
```

Crea el registro DNS A del dominio con esa IP. Espera a que el certificado aparezca como activo y verifica `https://$SCHOOLHUB_DOMAIN/readyz` y `/openapi.json`. La cuota de GKE zonal puede cubrir la administración del clúster. Los nodos, Cloud SQL y el tráfico se cobran según uso. [GKE](https://cloud.google.com/kubernetes-engine/pricing) · [Ingress](https://cloud.google.com/kubernetes-engine/docs/how-to/ingress-configuration) · [Secret Manager](https://cloud.google.com/kubernetes-engine/docs/how-to/secret-manager-managed-csi-component).

## 5. Monitoreo y cierre

En Monitoring registra un uptime check HTTPS a `/readyz`. Para los SLO selecciona el tráfico elegible del panel y la API, calcula respuestas exitosas sobre solicitudes elegibles, p95 y proporción de 5xx, con ventana de 30 días. Usa las métricas de carga del balanceador, los logs JSON y una alerta de indisponibilidad. En Logging, filtra `resource.type="k8s_container" AND resource.labels.namespace_name="schoolhub"`. Los logs incluyen estado, ruta y duración sin almacenar el cuerpo ni la cookie.

Antes de retirar el ambiente, exporta métricas, evidencia de presupuesto y el CSV de Billing del periodo. Conserva el respaldo autorizado de Cloud SQL. Elimina el Ingress y espera a que retire el balanceador antes de eliminar el clúster. Retira Cloud Run, Cloud SQL, IP, Armor y los recursos dedicados solo después de respaldar y confirmar la entrega.

