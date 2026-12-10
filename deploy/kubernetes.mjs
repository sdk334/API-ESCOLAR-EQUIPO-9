import process from 'node:process';

const namespace = 'schoolhub';
const cloud = process.env.SCHOOLHUB_TARGET === 'gke';
const imageRoot = process.env.SCHOOLHUB_IMAGE_ROOT || '';
const tag = process.env.SCHOOLHUB_TAG || 'local';
const dbHost = cloud ? process.env.SCHOOLHUB_DB_HOST : 'postgres';
const dns = cloud && process.env.SCHOOLHUB_DNS_IP;
const cloudProject = process.env.SCHOOLHUB_PROJECT;
if (cloud && (!cloudProject || !imageRoot || !/^\d+\.\d+\.\d+\.\d+$/.test(dbHost ?? '') || !dns)) {
    throw new Error('GKE requiere SCHOOLHUB_PROJECT, SCHOOLHUB_IMAGE_ROOT, SCHOOLHUB_DB_HOST (IP privada) y SCHOOLHUB_DNS_IP');
}

if (cloud && process.env.SCHOOLHUB_ALLOW_BILLABLE_PROJECT !== cloudProject) {
    throw new Error('GKE puede generar cargos. El perfil de gasto cero utiliza Kubernetes local.');
}

const domains = ['identidad', 'catalogo', 'expedientes', 'operaciones'];
const objects = [];
const ref = (name, key) => ({ secretKeyRef: { name, key } });
const env = (name, value) => typeof value === 'string' ? { name, value } : { name, valueFrom: value };
const serviceLabels = app => ({ app, tier: app === 'gateway' ? 'gateway' : 'api' });
const selector = app => ({ app });
const metadata = (name, extra) => ({ name, namespace, ...extra });
const add = (apiVersion, kind, name, spec, extra) => objects.push({
    apiVersion, kind, metadata: metadata(name, extra), ...(spec ? { spec } : {}),
});
const restricted = {
    allowPrivilegeEscalation: false,
    capabilities: { drop: ['ALL'] },
    readOnlyRootFilesystem: true,
};

objects.push({ apiVersion: 'v1', kind: 'Namespace', metadata: {
    name: namespace,
    labels: { 'pod-security.kubernetes.io/enforce': 'restricted' },
} });

for (const app of ['gateway', ...domains]) {
    const gateway = app === 'gateway';
    const port = gateway ? 8080 : 9000;
    const ports = [{ name: gateway ? 'http' : 'fpm', port }];
    if (gateway && !cloud) ports.push({ name: 'https', port: 8443 });
    add('v1', 'ServiceAccount', app);
    if (!cloud) objects.at(-1).automountServiceAccountToken = false;
    if (cloud && !gateway) {
        add('secrets-store.csi.x-k8s.io/v1', 'SecretProviderClass', 'db-' + app, {
            provider: 'gke',
            parameters: {
                secrets: '- resourceName: "projects/' + cloudProject + '/secrets/schoolhub-' + app +
                    '/versions/latest"\n  path: "password"\n',
            },
        });
    }
    add('v1', 'Service', app, { selector: selector(app), ports }, gateway && cloud ? {
        annotations: {
            'cloud.google.com/neg': '{"ingress":true}',
            'cloud.google.com/backend-config': '{"ports":{"http":"schoolhub"}}',
        },
    } : undefined);

    const allow = gateway ? {
        env: domains.map(domain => env(domain.toUpperCase() + '_UPSTREAM', domain + '.' + namespace + '.svc.cluster.local:9000')),
        readinessProbe: { httpGet: { path: '/healthz', port: 'http' }, periodSeconds: 2 },
        livenessProbe: { httpGet: { path: '/healthz', port: 'http' }, periodSeconds: 10 },
        volumeMounts: [
            { name: 'conf', mountPath: '/etc/nginx/conf.d' },
            ...(!cloud ? [{ name: 'tls', mountPath: '/etc/schoolhub-tls', readOnly: true }] : []),
        ],
    } : {
        env: [
            env('APP_DOMAIN', app), env('APP_SECURE_COOKIE', '1'), env('DB_HOST', dbHost),
            env('DB_USER', 'schoolhub_' + app), env('DB_SSLMODE', cloud ? 'require' : 'verify-full'),
            cloud ? env('DB_PASSWORD_FILE', '/var/run/schoolhub/password') :
                env('DB_PASSWORD', ref('db-' + app, 'password')),
            ...(!cloud ? [env('PGSSLROOTCERT', '/etc/schoolhub-ca/ca.crt')] : []),
            ...(cloud && process.env.SCHOOLHUB_FIRESTORE_PROJECT ? [
                env('FIRESTORE_PROJECT', process.env.SCHOOLHUB_FIRESTORE_PROJECT),
                env('FIRESTORE_DATABASE', process.env.SCHOOLHUB_FIRESTORE_DATABASE || '(default)'),
            ] : []),
        ],
        readinessProbe: {
            exec: { command: ['/bin/sh', '-ec', 'SCRIPT_FILENAME=/srv/schoolhub/router.php REQUEST_URI=/readyz REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q \'"status":"ok"\''] },
            periodSeconds: 5, timeoutSeconds: 4,
        },
        livenessProbe: { tcpSocket: { port: 'fpm' }, periodSeconds: 10 },
        volumeMounts: cloud ? [{ name: 'db-secret', mountPath: '/var/run/schoolhub', readOnly: true }] :
            [{ name: 'ca', mountPath: '/etc/schoolhub-ca', readOnly: true }],
    };
    add('apps/v1', 'Deployment', app, {
        ...(!['catalogo', 'expedientes'].includes(app) ? { replicas: 2 } : {}),
        selector: { matchLabels: selector(app) },
        strategy: { rollingUpdate: { maxUnavailable: 0, maxSurge: 1 } },
        template: {
            metadata: { labels: serviceLabels(app) },
            spec: {
                serviceAccountName: app,
                automountServiceAccountToken: false,
                securityContext: {
                    runAsNonRoot: true,
                    runAsUser: gateway ? 101 : 82,
                    runAsGroup: gateway ? 101 : 82,
                    fsGroup: gateway ? 101 : 82,
                    seccompProfile: { type: 'RuntimeDefault' },
                },
                topologySpreadConstraints: [{
                    maxSkew: 1, topologyKey: 'kubernetes.io/hostname',
                    whenUnsatisfiable: 'ScheduleAnyway', labelSelector: { matchLabels: selector(app) },
                }],
                containers: [{
                    name: app, image: imageRoot + 'schoolhub-' + (gateway ? 'gateway' : 'api') + ':' + tag,
                    imagePullPolicy: cloud ? 'IfNotPresent' : 'Never',
                    securityContext: restricted,
                    ports: ports.map(p => ({ name: p.name, containerPort: p.port })),
                    resources: { requests: { cpu: '50m', memory: gateway ? '24Mi' : '48Mi' },
                        limits: { cpu: '400m', memory: gateway ? '80Mi' : '192Mi' } },
                    ...allow,
                    volumeMounts: [...allow.volumeMounts, { name: 'tmp', mountPath: '/tmp' }],
                }],
                volumes: [
                    { name: 'tmp', emptyDir: { sizeLimit: '32Mi' } },
                    ...(gateway ? [
                        { name: 'conf', emptyDir: {} },
                        ...(!cloud ? [{ name: 'tls', secret: { secretName: 'gateway-tls' } }] : []),
                    ] : !cloud ? [{ name: 'ca', secret: { secretName: 'postgres-ca' } }] : [{
                        name: 'db-secret', csi: {
                            driver: 'secrets-store-gke.csi.k8s.io', readOnly: true,
                            volumeAttributes: { secretProviderClass: 'db-' + app },
                        },
                    }]),
                ],
            },
        },
    });
    add('policy/v1', 'PodDisruptionBudget', app, { minAvailable: 1, selector: { matchLabels: selector(app) } });
    if (['catalogo', 'expedientes'].includes(app)) {
        add('autoscaling/v2', 'HorizontalPodAutoscaler', app, {
            scaleTargetRef: { apiVersion: 'apps/v1', kind: 'Deployment', name: app },
            minReplicas: 2, maxReplicas: 4,
            metrics: [{ type: 'Resource', resource: { name: 'cpu', target: { type: 'Utilization', averageUtilization: 60 } } }],
        });
    }
}

if (!cloud) {
    add('v1', 'Service', 'postgres', { clusterIP: 'None', publishNotReadyAddresses: true, selector: selector('postgres'), ports: [{ port: 5432 }] });
    add('apps/v1', 'StatefulSet', 'postgres', {
        serviceName: 'postgres',
        replicas: 1,
        selector: { matchLabels: selector('postgres') },
        template: {
            metadata: { labels: { app: 'postgres' } },
            spec: {
                automountServiceAccountToken: false,
                securityContext: { runAsUser: 70, runAsGroup: 70, fsGroup: 70, runAsNonRoot: true,
                    seccompProfile: { type: 'RuntimeDefault' } },
                containers: [{
                    name: 'postgres', image: 'schoolhub-postgres:local', imagePullPolicy: 'Never',
                    args: ['-c', 'ssl=on', '-c', 'ssl_min_protocol_version=TLSv1.3',
                        '-c', 'ssl_cert_file=/etc/db-tls/tls.crt', '-c', 'ssl_key_file=/etc/db-tls/tls.key',
                        '-c', 'hba_file=/etc/schoolhub/pg_hba.conf'],
                    securityContext: { ...restricted, readOnlyRootFilesystem: false },
                    resources: { requests: { cpu: '100m', memory: '128Mi' }, limits: { cpu: '900m', memory: '512Mi' } },
                    env: [
                        env('POSTGRES_DB', 'schoolhub'), env('POSTGRES_USER', 'schoolhub_owner'),
                        env('POSTGRES_PASSWORD', ref('db-owner', 'password')),
                        env('PGDATA', '/var/lib/postgresql/data/pgdata'),
                        ...domains.map(d => env(d.toUpperCase() + '_PASSWORD', ref('db-' + d, 'password'))),
                    ],
                    readinessProbe: { exec: { command: ['pg_isready', '-h', '127.0.0.1', '-U', 'schoolhub_owner', '-d', 'schoolhub'] }, periodSeconds: 3 },
                    volumeMounts: [
                        { name: 'pgdata', mountPath: '/var/lib/postgresql/data' },
                        { name: 'tls', mountPath: '/etc/db-tls', readOnly: true },
                        { name: 'schema', mountPath: '/etc/schoolhub', readOnly: true },
                        { name: 'schema', mountPath: '/docker-entrypoint-initdb.d/01-schoolhub.sh', subPath: 'init.sh', readOnly: true },
                    ],
                }],
                volumes: [
                    { name: 'tls', secret: { secretName: 'postgres-tls', defaultMode: 416 } },
                    { name: 'schema', configMap: { name: 'postgres-schema' } },
                ],
            },
        },
        volumeClaimTemplates: [{
            metadata: { name: 'pgdata' },
            spec: { accessModes: ['ReadWriteOnce'], resources: { requests: { storage: '1Gi' } } },
        }],
    });
    add('batch/v1', 'Job', 'seed', {
        backoffLimit: 4,
        template: {
            metadata: { labels: { app: 'seed' } },
            spec: {
                automountServiceAccountToken: false, restartPolicy: 'OnFailure',
                securityContext: { runAsUser: 82, runAsGroup: 82, runAsNonRoot: true,
                    seccompProfile: { type: 'RuntimeDefault' } },
                containers: [{
                    name: 'seed', image: 'schoolhub-api:' + tag, imagePullPolicy: 'Never',
                    command: ['php', '/srv/schoolhub/seed.php'], securityContext: restricted,
                    env: [
                        env('DB_HOST', 'postgres'), env('DB_SSLMODE', 'verify-full'),
                        env('PGSSLROOTCERT', '/etc/schoolhub-ca/ca.crt'),
                        env('DB_USER', 'schoolhub_owner'), env('DB_PASSWORD', ref('db-owner', 'password')),
                        env('DEMO_PASSWORD', ref('demo-login', 'password')),
                    ],
                    volumeMounts: [{ name: 'ca', mountPath: '/etc/schoolhub-ca', readOnly: true }],
                }],
                volumes: [{ name: 'ca', secret: { secretName: 'postgres-ca' } }],
            },
        },
    });
}

const match = labels => ({ podSelector: { matchLabels: labels } });
const cidr = block => ({ ipBlock: { cidr: block } });
const port = (number, protocol = 'TCP') => ({ port: number, protocol });
const identityAndGoogle = cloud ? [
    { to: [cidr('169.254.169.254/32')], ports: [port(80)] },
    { to: [cidr('169.254.169.252/32')], ports: [port(988)] },
    { to: [cidr('199.36.153.8/30'), cidr('199.36.153.4/30')], ports: [port(443)] },
] : [];
add('networking.k8s.io/v1', 'NetworkPolicy', 'default-deny', {
    podSelector: {}, policyTypes: ['Ingress', 'Egress'],
});
add('networking.k8s.io/v1', 'NetworkPolicy', 'dns', {
    podSelector: {}, policyTypes: ['Egress'],
    egress: [{ to: [{
        namespaceSelector: { matchLabels: { 'kubernetes.io/metadata.name': 'kube-system' } },
        podSelector: { matchLabels: { 'k8s-app': 'kube-dns' } },
    }, ...(cloud ? [cidr(dns + '/32')] : [])], ports: [port(53, 'UDP'), port(53)] }],
});
add('networking.k8s.io/v1', 'NetworkPolicy', 'gateway', {
    ...match({ app: 'gateway' }), policyTypes: ['Ingress', 'Egress'],
    ingress: cloud ? [{ from: [cidr('35.191.0.0/16'), cidr('130.211.0.0/22')], ports: [port(8080)] }] : [],
    egress: [{ to: [match({ tier: 'api' })], ports: [port(9000)] }],
});
add('networking.k8s.io/v1', 'NetworkPolicy', 'api', {
    ...match({ tier: 'api' }), policyTypes: ['Ingress', 'Egress'],
    ingress: [{ from: [match({ app: 'gateway' })], ports: [port(9000)] }],
    egress: [{ to: [cloud ? cidr(dbHost + '/32') : match({ app: 'postgres' })], ports: [port(5432)] },
        ...identityAndGoogle],
});
if (!cloud) {
    add('networking.k8s.io/v1', 'NetworkPolicy', 'postgres', {
        ...match({ app: 'postgres' }), policyTypes: ['Ingress'],
        ingress: [{ from: [match({ tier: 'api' }), match({ app: 'seed' })], ports: [port(5432)] }],
    });
    add('networking.k8s.io/v1', 'NetworkPolicy', 'seed', {
        ...match({ app: 'seed' }), policyTypes: ['Egress'],
        egress: [{ to: [match({ app: 'postgres' })], ports: [port(5432)] }],
    });
}

console.log(JSON.stringify({ apiVersion: 'v1', kind: 'List', items: objects }, null, 2));

