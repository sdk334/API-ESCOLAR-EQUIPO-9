const {
    SCHOOLHUB_PROJECT: project,
    SCHOOLHUB_IMAGE_ROOT: images,
    SCHOOLHUB_TAG: tag,
    SCHOOLHUB_DB_HOST: db,
    SCHOOLHUB_NETWORK: network = 'schoolhub',
    SCHOOLHUB_SUBNET: subnet = 'schoolhub',
    SCHOOLHUB_FIRESTORE_DATABASE: firestoreDatabase = '(default)',
} = process.env;

if (!project || !images || !tag || !/^\d+\.\d+\.\d+\.\d+$/.test(db ?? '')) {
    throw Error('Configura SCHOOLHUB_PROJECT, SCHOOLHUB_IMAGE_ROOT, SCHOOLHUB_TAG y SCHOOLHUB_DB_HOST');
}

if (process.env.SCHOOLHUB_ALLOW_BILLABLE_PROJECT !== project) {
    throw Error('Cloud Run puede generar cargos. El perfil de gasto cero utiliza Kubernetes local.');
}

const env = (name, value) => ({ name, value });
const domains = ['IDENTIDAD', 'CATALOGO', 'EXPEDIENTES', 'OPERACIONES'];

console.log(JSON.stringify({
    apiVersion: 'serving.knative.dev/v1',
    kind: 'Service',
    metadata: {
        name: 'schoolhub-f6',
        annotations: { 'run.googleapis.com/ingress': 'all' },
    },
    spec: {
        template: {
            metadata: {
                annotations: {
                    'autoscaling.knative.dev/minScale': '0',
                    'autoscaling.knative.dev/maxScale': '3',
                    'run.googleapis.com/execution-environment': 'gen2',
                    'run.googleapis.com/network-interfaces': JSON.stringify([{ network, subnetwork: subnet }]),
                    'run.googleapis.com/vpc-access-egress': 'private-ranges-only',
                    'run.googleapis.com/container-dependencies': '{"gateway":["php"]}',
                },
            },
            spec: {
                serviceAccountName: 'schoolhub-cloudrun@' + project + '.iam.gserviceaccount.com',
                containerConcurrency: 8,
                timeoutSeconds: 30,
                containers: [
                    {
                        name: 'gateway',
                        image: images + 'schoolhub-gateway:' + tag,
                        ports: [{ name: 'http1', containerPort: 8080 }],
                        env: domains.map(d => env(d + '_UPSTREAM', '127.0.0.1:9000')),
                        resources: { limits: { cpu: '1', memory: '256Mi' } },
                    },
                    {
                        name: 'php',
                        image: images + 'schoolhub-api:' + tag,
                        startupProbe: { tcpSocket: { port: 9000 }, periodSeconds: 2, failureThreshold: 15 },
                        env: [
                            env('APP_DOMAIN', 'all'), env('APP_SECURE_COOKIE', '1'),
                            env('DB_HOST', db), env('DB_SSLMODE', 'require'), env('DB_USER', 'schoolhub_cloudrun'),
                            { name: 'DB_PASSWORD', valueFrom: { secretKeyRef: { name: 'schoolhub-cloudrun', key: 'latest' } } },
                            env('FIRESTORE_PROJECT', project), env('FIRESTORE_DATABASE', firestoreDatabase),
                        ],
                        resources: { limits: { cpu: '1', memory: '256Mi' } },
                    },
                ],
            },
        },
    },
}, null, 2));

