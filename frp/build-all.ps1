$ErrorActionPreference = 'Stop'

$targets = @(
  @{ Os = 'linux';   Arch = 'amd64' },
  @{ Os = 'linux';   Arch = '386' },
  @{ Os = 'linux';   Arch = 'arm64' },
  @{ Os = 'linux';   Arch = 'arm';   Arm = '5' },
  @{ Os = 'linux';   Arch = 'arm';   Arm = '6' },
  @{ Os = 'linux';   Arch = 'arm';   Arm = '7' },
  @{ Os = 'linux';   Arch = 'mips' },
  @{ Os = 'linux';   Arch = 'mipsle' },
  @{ Os = 'linux';   Arch = 'mips64' },
  @{ Os = 'linux';   Arch = 'mips64le' },
  @{ Os = 'linux';   Arch = 'riscv64' },
  @{ Os = 'linux';   Arch = 's390x' },
  @{ Os = 'darwin';  Arch = 'amd64' },
  @{ Os = 'darwin';  Arch = 'arm64' },
  @{ Os = 'windows'; Arch = 'amd64' },
  @{ Os = 'windows'; Arch = '386' },
  @{ Os = 'windows'; Arch = 'arm64' }
)

$env:CGO_ENABLED = '0'
$LDFLAGS = '-s -w'
$root = (Get-Location).Path
$distDir = Join-Path $root 'bin\dist'
if (-not (Test-Path $distDir)) { New-Item -ItemType Directory -Path $distDir | Out-Null }

$ok = 0
$fail = 0
$failed = @()

foreach ($t in $targets) {
  $env:GOOS = $t.Os
  $env:GOARCH = $t.Arch
  $armTag = ''
  if ($t.Arch -eq 'arm' -and $t.Arm) {
    $env:GOARM = $t.Arm
    $armTag = "_v$($t.Arm)"
  } else {
    Remove-Item Env:GOARM -ErrorAction SilentlyContinue
  }
  $name = "$($t.Os)_$($t.Arch)$armTag"
  $ext = if ($t.Os -eq 'windows') { '.exe' } else { '' }
  $outDir = Join-Path $distDir $name
  if (-not (Test-Path $outDir)) { New-Item -ItemType Directory -Path $outDir | Out-Null }

  Write-Host ("=== Building {0} ===" -f $name) -ForegroundColor Cyan

  $outFrps = Join-Path $outDir ("frps" + $ext)
  & go build -trimpath -ldflags $LDFLAGS -tags frps -o $outFrps ./cmd/frps
  if ($LASTEXITCODE -ne 0) {
    Write-Host ("  FAIL frps {0}" -f $name) -ForegroundColor Red
    $fail++; $failed += "frps/$name"; continue
  }
  $ok++

  $outFrpc = Join-Path $outDir ("frpc" + $ext)
  & go build -trimpath -ldflags $LDFLAGS -tags frpc -o $outFrpc ./cmd/frpc
  if ($LASTEXITCODE -ne 0) {
    Write-Host ("  FAIL frpc {0}" -f $name) -ForegroundColor Red
    $fail++; $failed += "frpc/$name"; continue
  }
  $ok++

  $f1 = [math]::Round((Get-Item $outFrps).Length / 1MB, 2)
  $f2 = [math]::Round((Get-Item $outFrpc).Length / 1MB, 2)
  Write-Host ("  OK  frps={0}MB  frpc={1}MB" -f $f1, $f2) -ForegroundColor Green
}

Write-Host ""
Write-Host ("=== Summary: OK={0}  FAIL={1} ===" -f $ok, $fail) -ForegroundColor Yellow
if ($failed.Count -gt 0) {
  Write-Host "Failed targets:" -ForegroundColor Red
  $failed | ForEach-Object { Write-Host "  $_" }
  exit 1
}
Write-Host "All targets built successfully." -ForegroundColor Green
