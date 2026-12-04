# Number of application copies, for example: scale-app.ps1 3
param([Parameter(Mandatory)][int]$Replicas)
& "$PSScriptRoot\scalable.ps1" scale -Replicas $Replicas
