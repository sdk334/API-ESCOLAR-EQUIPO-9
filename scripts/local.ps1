param(
    [string]$K3d = 'k3d',
    [string]$OpenSsl = 'openssl',
    [string]$State = (Join-Path $env:LOCALAPPDATA 'SchoolHub/Demo'),
    [switch]$SkipBuild
)
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path $PSScriptRoot)
function Invoke-Native {
    param([string]$Program, [string[]]$NativeArgs)
    & $Program @NativeArgs
    if ($LASTEXITCODE -ne 0) { throw "$Program falló (código $LASTEXITCODE)" }
}
function Kube { Invoke-Native kubectl (@('--kubeconfig', "$State/kubeconfig") + $args) }

function Apply {
    param([string[]]$Manifest)
    $Manifest | & kubectl --kubeconfig "$State/kubeconfig" apply -f -
    if ($LASTEXITCODE -ne 0) { throw 'No se pudo aplicar el manifiesto' }
}
function Secret {
    param([string]$Name, [string]$Path)
    Apply (Kube -n schoolhub create secret generic $Name "--from-file=password=$Path" --dry-run=client -o yaml)
}
function New-Password {
    param([string]$Path)
    if (!(Test-Path -LiteralPath $Path)) {
        $random = [byte[]]::new(24)
        $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
        try { $rng.GetBytes($random) } finally { $rng.Dispose() }
        [IO.File]::WriteAllText($Path, 'Aa9!' + [Convert]::ToBase64String($random))
    }
}
New-Item -ItemType Directory -Force -Path $State | Out-Null
if (!(Test-Path "$State/kubeconfig")) {
    $clusters = Invoke-Native $K3d @('cluster', 'list', '-o', 'json') | ConvertFrom-Json
    if ('schoolhub-demo' -notin $clusters.name) {
        Invoke-Native $K3d @('cluster','create','schoolhub-demo','--agents','1','--no-lb','--timeout','180s',
            '--image','rancher/k3s:v1.35.5-k3s1','--api-port','127.0.0.1:6551','--kubeconfig-update-default=false','--kubeconfig-switch-context=false',
            '--k3s-arg=--disable=traefik@server:0','--k3s-arg=--disable=servicelb@server:0')
    }
    $config = (Invoke-Native $K3d @('kubeconfig','get','schoolhub-demo')) -join "`n"
    [IO.File]::WriteAllText("$State/kubeconfig", $config.Replace('https://host.docker.internal:', 'https://127.0.0.1:'))
}
if (!(Test-Path "$State/pg.crt")) {
    Invoke-Native $OpenSsl @('req','-x509','-newkey','rsa:2048','-nodes','-days','30','-subj','/CN=postgres',
        '-addext','subjectAltName=DNS:postgres','-keyout',"$State/pg.key",'-out',"$State/pg.crt")
}
if (!(Test-Path "$State/gateway.crt")) {
    Invoke-Native $OpenSsl @('req','-x509','-newkey','rsa:2048','-nodes','-days','30','-subj','/CN=localhost',
        '-addext','subjectAltName=DNS:localhost,IP:127.0.0.1','-keyout',"$State/gateway.key",'-out',"$State/gateway.crt")
}
if (!$SkipBuild) {
    Invoke-Native docker @('build','--provenance=false','--target','api','-t','schoolhub-api:local','.')
    Invoke-Native docker @('build','--provenance=false','--target','gateway','-t','schoolhub-gateway:local','.')
    Invoke-Native docker @('build','--provenance=false','--target','postgres-local','-t','schoolhub-postgres:local','.')
}

$targetPlatform = 'linux/' + (Invoke-Native docker @('version','--format','{{.Server.Arch}}'))
$archive = Join-Path $State 'images.tar'
try {
    Invoke-Native docker @('image','save','--platform',$targetPlatform,'--output',$archive,
        'schoolhub-api:local','schoolhub-gateway:local','schoolhub-postgres:local')
    foreach ($node in @('k3d-schoolhub-demo-server-0','k3d-schoolhub-demo-agent-0')) {
        $nodeArchive = '/tmp/schoolhub-images.tar'
        Invoke-Native docker @('cp',$archive,"${node}:$nodeArchive")
        try {
            Invoke-Native docker @('exec',$node,'ctr','-n','k8s.io','images','import','--platform',$targetPlatform,$nodeArchive)
        } finally {
            Invoke-Native docker @('exec',$node,'rm','-f',$nodeArchive)
        }
    }
} finally {
    if (Test-Path -LiteralPath $archive) { Remove-Item -LiteralPath $archive }
}
Apply (Kube create namespace schoolhub --dry-run=client -o yaml)
foreach ($domain in @('owner','identidad','catalogo','expedientes','operaciones')) {
    New-Password "$State/db-$domain"
    Secret "db-$domain" "$State/db-$domain"
}
New-Password "$State/demo-login"
Secret 'demo-login' "$State/demo-login"
Apply (Kube -n schoolhub create secret tls postgres-tls "--cert=$State/pg.crt" "--key=$State/pg.key" --dry-run=client -o yaml)
Apply (Kube -n schoolhub create secret generic postgres-ca "--from-file=ca.crt=$State/pg.crt" --dry-run=client -o yaml)
Apply (Kube -n schoolhub create secret generic gateway-tls "--from-file=tls.crt=$State/gateway.crt" `
    "--from-file=tls.key=$State/gateway.key" --from-file=deploy/nginx/listen.conf --dry-run=client -o yaml)
Apply (Kube -n schoolhub create configmap postgres-schema --from-file=deploy/postgres/schema.sql `
    --from-file=deploy/postgres/init.sh --from-file=deploy/postgres/pg_hba.conf --dry-run=client -o yaml)
$previousGateway = Kube -n schoolhub get deployment gateway --ignore-not-found -o name
$previousTarget = $env:SCHOOLHUB_TARGET
$env:SCHOOLHUB_TARGET = 'local'
try {
    $resources = (Invoke-Native node @('deploy/kubernetes.mjs') | Out-String) | ConvertFrom-Json
    $seed = $resources.items | Where-Object kind -eq Job
    $resources.items = @($resources.items | Where-Object kind -ne Job)
    Apply (ConvertTo-Json -InputObject $resources -Depth 80)
} finally {
    $env:SCHOOLHUB_TARGET = $previousTarget
}
Kube -n schoolhub rollout status statefulset/postgres --timeout=300s
$previousSeed = Kube -n schoolhub get job seed --ignore-not-found -o json
if ($previousSeed -and (($previousSeed | Out-String | ConvertFrom-Json).status.conditions |
    Where-Object { $_.type -eq 'Failed' -and $_.status -eq 'True' })) {
    Kube -n schoolhub delete job seed
}
Apply (ConvertTo-Json -InputObject $seed -Depth 80)
Kube -n schoolhub wait --for=condition=complete job/seed --timeout=120s
$deployments = @('gateway','identidad','catalogo','expedientes','operaciones') | ForEach-Object { "deployment/$_" }
if ($previousGateway) {
    Kube -n schoolhub rollout restart @deployments
}
foreach ($deployment in $deployments) {
    Kube -n schoolhub rollout status $deployment --timeout=120s
}
Kube -n schoolhub get 'pods,hpa'
Write-Host "Estado local y credenciales ficticias en $State"
Write-Host "Para abrir el panel, ejecuta kubectl --kubeconfig `"$State/kubeconfig`" -n schoolhub port-forward svc/gateway 8443:8443"

