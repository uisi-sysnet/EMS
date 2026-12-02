$ErrorActionPreference = 'Stop'
$os = Get-CimInstance Win32_OperatingSystem
$computer = Get-CimInstance Win32_ComputerSystem
$cpu = @(Get-CimInstance Win32_Processor)
$memory = @(Get-CimInstance Win32_PhysicalMemory)
$configs = @(Get-CimInstance Win32_NetworkAdapterConfiguration)
@{
    total_memory = [long]$os.TotalVisibleMemorySize * 1024
    free_memory = [long]$os.FreePhysicalMemory * 1024
    cpu_percent = ($cpu | Measure-Object LoadPercentage -Average).Average
    cores = [int]$computer.NumberOfLogicalProcessors
    boot_time = $os.LastBootUpTime.ToString('o')
    device_model = "$($computer.Manufacturer) $($computer.Model)"
    cpu_model = ($cpu.Name -join ', ')
    os_version = "$($os.Caption) ($($os.Version))"
    storage = (@(Get-CimInstance Win32_DiskDrive).Model -join ', ')
    slots_total = [int](Get-CimInstance Win32_PhysicalMemoryArray | Measure-Object MemoryDevices -Sum).Sum
    sticks = @($memory | ForEach-Object { @{ locator = $_.DeviceLocator; size = ('{0:N1} GB' -f ($_.Capacity / 1GB)); type = "SMBIOS $($_.SMBIOSMemoryType)"; speed = "$($_.Speed) MHz" } })
    ports = @(Get-CimInstance Win32_NetworkAdapter | Where-Object PhysicalAdapter | ForEach-Object {
        $adapter = $_
        $config = $configs | Where-Object Index -eq $adapter.Index | Select-Object -First 1
        $address = [string]($config.IPAddress | Select-Object -First 1)
        @{ name = [string]$adapter.NetConnectionID; active = ($adapter.NetConnectionStatus -eq 2); speed = $(if ($adapter.NetConnectionStatus -eq 2) { "$([math]::Round($adapter.Speed / 1000000)) Mbps" } else { $null }); ip_cidr = $(if ($address) { $address } else { $null }) }
    })
} | ConvertTo-Json -Depth 5 -Compress
