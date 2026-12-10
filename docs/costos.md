# Costos y presupuesto en pesos mexicanos

**Modo de entrega con gasto de nube cero.** SchoolHub se ejecuta en Kubernetes local, con datos ficticios y sin recursos facturables de Google Cloud. Costo de nube del ensayo: **0.00 MXN**. No se midió el costo de la electricidad ni del equipo local.

**Vigilancia de la cuenta.** Se verificó que la cuenta factura en MXN y que el proyecto `schoolhub-equipo9-sdk334` quedó sin facturación vinculada. El 9 de diciembre de 2026 quedó guardada la alerta mensual «Aviso de primer cargo | SchoolHub» con objetivo de **0.00 MXN** y umbral de 100 % sobre gasto real. La regla cubre los proyectos vinculados a la cuenta y conserva los destinatarios de facturación existentes. Una alerta se basa en el gasto registrado y puede llegar con retraso. [Presupuestos de Google Cloud](https://cloud.google.com/billing/docs/how-to/budgets).

## Referencia de la arquitectura administrada

Escenario hipotético para Iowa (us-central1), 730 horas al mes, antes de impuestos, tráfico y cargos variables. Conversión de tarifas de lista con el tipo de cambio publicado por Banco de México en el DOF el 9 de diciembre de 2026, de 19.9158 pesos mexicanos por unidad de la moneda base. Las partidas se redondearon al centavo. Google aplica la tarifa en la moneda de la cuenta y los créditos que correspondan. [Banco de México](https://www.banxico.org.mx/tipcamb/tipCamMIAction.do).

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

Sin crédito de administración GKE se añadirían **1,453.85 MXN**. El egreso, los respaldos, el DNS y los componentes auxiliares dependen del uso. El escenario administrado es una estimación para la rúbrica y no se provisionó.

Reproducir con los mismos componentes en la [calculadora de Google Cloud](https://cloud.google.com/products/calculator). Fuentes de tarifas: [Compute Engine](https://cloud.google.com/products/compute/pricing/general-purpose), [GKE](https://cloud.google.com/kubernetes-engine/pricing), [Cloud SQL](https://cloud.google.com/sql/pricing), [Red](https://cloud.google.com/vpc/network-pricing) y [Cloud Armor](https://cloud.google.com/armor/pricing).
