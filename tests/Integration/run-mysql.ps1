param(
    [string] $BackendImage = 'fitosanitarios-v2-dev-backend',
    [string] $MySqlImage = 'mysql:8.0.46',
    [switch] $Benchmark,
    [switch] $Inventory
)

$ErrorActionPreference = 'Stop'
if ($Benchmark -and $Inventory) {
    throw 'Seleccione una sola suite.'
}
$dockerOptions = @('--context', 'desktop-linux')
$backendRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$testId = [Guid]::NewGuid().ToString('N').Substring(0, 12)
$testNetwork = "fitosanitarios-43-test-$testId"
$testDatabaseContainer = "fitosanitarios-43-mysql-$testId"
$testDatabase = 'fitosanitarios_43_test'
$testPassword = [Guid]::NewGuid().ToString('N')
$testJwt = [Guid]::NewGuid().ToString('N') + [Guid]::NewGuid().ToString('N')
$testAppKey = 'base64:' + [Convert]::ToBase64String([Text.Encoding]::ASCII.GetBytes([Guid]::NewGuid().ToString('N')))

function Invoke-TestDocker {
    & docker @dockerOptions @args
    if ($LASTEXITCODE -ne 0) {
        throw "Docker terminó con código $LASTEXITCODE."
    }
}

$networkCreated = $false
$databaseCreated = $false
try {
    Invoke-TestDocker image inspect --format '{{.Id}}' $BackendImage $MySqlImage | Out-Null
    Invoke-TestDocker network create --internal $testNetwork | Out-Null
    $networkCreated = $true
    $databaseArgs = @(
        'run', '--pull=never', '--detach', '--rm', '--name', $testDatabaseContainer,
        '--network', $testNetwork, '--network-alias', 'fitosanitarios-43-db', '--tmpfs', '/var/lib/mysql',
        '-e', "MYSQL_DATABASE=$testDatabase", '-e', "MYSQL_ROOT_PASSWORD=$testPassword", '-e', 'MYSQL_ROOT_HOST=%',
        $MySqlImage, '--innodb-lock-wait-timeout=15'
    )
    Invoke-TestDocker @databaseArgs | Out-Null
    $databaseCreated = $true

    $databaseReady = $false
    $probeArgs = @(
        'exec', '-e', "MYSQL_PWD=$testPassword", $testDatabaseContainer,
        'sh', '-c', "mysql --protocol=tcp -h 127.0.0.1 -u root $testDatabase -e 'SELECT 1' >/dev/null 2>&1"
    )
    for ($attempt = 0; $attempt -lt 45; $attempt++) {
        & docker @dockerOptions @probeArgs | Out-Null
        if ($LASTEXITCODE -eq 0) {
            $databaseReady = $true
            break
        }
        Start-Sleep -Seconds 1
    }
    if (-not $databaseReady) {
        throw 'MySQL descartable no estuvo listo a tiempo.'
    }

    $mounts = foreach ($directory in @('app', 'database', 'routes', 'tests')) {
        $source = Join-Path $backendRoot $directory
        '--volume'
        "$($source):/app/$($directory):ro"
    }
    $bootstrap = Join-Path $backendRoot 'bootstrap/app.php'
    $mounts += @('--volume', "$($bootstrap):/app/bootstrap/app.php:ro")
    $inventoryConfig = Join-Path $backendRoot 'config/inventory.php'
    $mounts += @('--volume', "$($inventoryConfig):/app/config/inventory.php:ro")
    $testEnvironment = @(
        '-e', 'APP_ENV=testing', '-e', 'APP_DEBUG=false', '-e', "APP_KEY=$testAppKey", '-e', "JWT_SECRET=$testJwt",
        '-e', 'DB_CONNECTION=mysql', '-e', 'DB_URL=', '-e', 'DB_HOST=fitosanitarios-43-db',
        '-e', "DB_DATABASE=$testDatabase", '-e', 'DB_USERNAME=root', '-e', "DB_PASSWORD=$testPassword",
        '-e', 'CACHE_STORE=array', '-e', 'SESSION_DRIVER=array', '-e', 'BCRYPT_ROUNDS=4'
    )
    $runArgs = @('run', '--pull=never', '--rm', '--network', $testNetwork) + $mounts + $testEnvironment + @($BackendImage)
    if ($Inventory) {
        Invoke-TestDocker @runArgs vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php --filter 'InventorySchemaTest|InventoryReceptionTest|InventoryApplicationsTest|InventoryMaintenanceTest|InventoryConsolidationTest' tests/Feature
        Invoke-TestDocker @runArgs php artisan migrate:rollback --step=10 --force --no-interaction
        Invoke-TestDocker @runArgs php artisan migrate --force --no-interaction --seed --seeder=InventarioDemoSeeder
    }
    elseif ($Benchmark) {
        Invoke-TestDocker @runArgs php artisan migrate --force --no-interaction
        Invoke-TestDocker @runArgs php tests/Integration/benchmark-mysql.php
    }
    else {
        Invoke-TestDocker @runArgs php artisan migrate --force --no-interaction
        Invoke-TestDocker @runArgs vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php tests/Integration/MySqlIntegrityTest.php
    }
}
finally {
    if ($databaseCreated) {
        Invoke-TestDocker stop $testDatabaseContainer | Out-Null
    }
    if ($networkCreated) {
        Invoke-TestDocker network rm $testNetwork | Out-Null
    }
}
