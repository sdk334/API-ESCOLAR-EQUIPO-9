# SchoolHub · Equipo 9

Desarrollamos SchoolHub como proyecto integrador de Sistemas Distribuidos para el grupo 7CV1 de ESCOM-IPN. El panel permite administrar alumnos, grupos y materias, registrar asistencias y calificaciones, y consultar la información que le corresponde a cada usuario según su rol.

Partimos de la aplicación que ya teníamos en PHP. La API y los datos dependían de una sola instancia y de un archivo JSON. Conservamos el panel y dividimos la API en cuatro servicios. Identidad se encarga del acceso y las cuentas. Catálogo maneja la organización escolar, Expedientes lleva el seguimiento académico y Operaciones reúne el mantenimiento y las notificaciones. Usamos PostgreSQL para que las réplicas trabajen con los mismos datos. Un gateway NGINX sirve el panel y dirige cada petición al servicio correspondiente.

## Cómo levantar la demo en Kubernetes

Corrimos la demo en un clúster local de k3d con dos nodos. Así pudimos comprobar el funcionamiento de Kubernetes con **0.00 MXN en cargos de nube**. En Google Cloud dejamos la facturación deshabilitada para el proyecto `schoolhub-equipo9-sdk334` y documentamos la alerta de presupuesto de la cuenta. [Costos en pesos mexicanos y configuración de la alerta](docs/costos.md).

En Windows usamos Docker Desktop con contenedores Linux, PowerShell, `kubectl`, `k3d`, Node.js 20 o posterior y OpenSSL. Este ejemplo usa la instalación habitual de Git para Windows para encontrar OpenSSL. Ejecuta el siguiente bloque desde la raíz del repositorio.

```powershell
./scripts/local.ps1 -OpenSsl 'C:/Program Files/Git/usr/bin/openssl.exe'
$state = Join-Path $env:LOCALAPPDATA 'SchoolHub/Demo'
kubectl --kubeconfig "$state/kubeconfig" -n schoolhub port-forward svc/gateway 8443:8443
```

Deja abierta esa consola y entra en [https://localhost:8443](https://localhost:8443). El certificado que genera el script para esta demo está en `$state/gateway.crt`.

Preparamos las cuentas ficticias `admin`, `docente`, `alumno`, `alumno2` y `tutor` para recorrer los distintos menús. El script genera su contraseña y la guarda en `$state/demo-login`.

## Cómo comprobamos que funciona

Primero revisamos que los dos nodos estuvieran en `Ready` y que las réplicas de los servicios estuvieran disponibles. Después entramos como `admin` y abrimos **Mantenimiento → Health Check**. El botón ejecuta una consulta de solo lectura en PostgreSQL. En la demo vimos el mensaje **«Sistema saludable · PostgreSQL disponible»** y confirmamos la respuesta en las dos réplicas de Operaciones. La captura es la figura E.20 de los [anexos de evidencia](output/pdf/SchoolHub-Anexos-Evidencia.pdf).

Con el reenvío de puerto activo, abre otra consola en la raíz del repositorio y ejecuta el siguiente bloque.

```powershell
$state = Join-Path $env:LOCALAPPDATA 'SchoolHub/Demo'
kubectl --kubeconfig "$state/kubeconfig" get nodes
kubectl --kubeconfig "$state/kubeconfig" -n schoolhub get deploy,pods,hpa
kubectl --kubeconfig "$state/kubeconfig" -n schoolhub top pods
kubectl --kubeconfig "$state/kubeconfig" -n schoolhub logs -l app=gateway --tail=10

$env:NODE_EXTRA_CA_CERTS = "$state/gateway.crt"
$env:SCHOOLHUB_EVIDENCE = "$PWD/docs/evidencia-local.json"
node scripts/verificar.mjs
```

Con el script de verificación probamos el inicio de sesión por rol, los permisos para consultar expedientes y el Health Check. También probamos el alta y la baja de un alumno temporal, la actualización de una calificación y la lectura con varias solicitudes al mismo tiempo. Durante la prueba de carga, el script elimina un pod de Catálogo y comprueba que Kubernetes lo sustituya. Ejecuta esta prueba en el clúster de demostración.

## Cómo trabajar con la versión PHP

Dejamos una opción para modificar el panel y probar la API con PHP 8.1 o posterior y soporte para Argon2id. Desde la raíz del repositorio, ejecuta el siguiente comando y abre [http://localhost:8000](http://localhost:8000).

```sh
php -S localhost:8000 -t . deploy/php/local-router.php
```

Esta versión requiere un archivo de demostración en `data/database.json`. Cuando una cuenta con contraseña antigua inicia sesión correctamente por primera vez, la aplicación actualiza el hash a Argon2id. Para probar el proyecto con los archivos de la entrega, usa la demo de Kubernetes. El despliegue genera sus propias cuentas y carga los datos ficticios en PostgreSQL.

## Documentación y entregables

- El [contrato OpenAPI](docs/openapi.json) describe `POST /api/iniciar_sesion.php` y los recursos `/api/v1/alumnos`, `/api/v1/grupos` y `/api/v1/calificaciones`.
- En la [guía de Google Cloud](docs/gcp.md) explicamos nuestra propuesta con Cloud Run para la fase de contenedores y GKE para el despliegue final.
- El [reporte final con anexos](output/pdf/SchoolHub-Reporte-Final-Con-Anexos.pdf) reúne los resultados por fase y las capturas del clúster y del panel. También se pueden consultar por separado el [reporte final](output/pdf/SchoolHub-Reporte-Final.pdf), los [anexos de evidencia](output/pdf/SchoolHub-Anexos-Evidencia.pdf), la [evidencia de las pruebas locales](docs/evidencia-local.json) y la [verificación de seguridad](docs/evidencia-seguridad.md).
- La [propuesta inicial](output/pdf/SchoolHub-Propuesta.pdf), la [arquitectura por fase](docs/arquitectura.md) y la [bitácora](docs/bitacora.md) muestran cómo fuimos desarrollando el proyecto. El [guion](docs/exposicion.md) y el [PowerPoint editable](output/pptx/SchoolHub-Exposicion.pptx) acompañan la exposición.
