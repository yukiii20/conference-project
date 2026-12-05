<?php
// CPU, memory and network of every container of this environment, in Prometheus format. It reads the Docker API
// through docker-api, a proxy that allows only listing containers and reading their figures.
declare(strict_types=1);
header('Content-Type: text/plain; version=0.0.4');
$api = 'http://docker-api:2375';
$get = static fn (string $path) => json_decode((string) @file_get_contents($api . $path, false, stream_context_create(['http' => ['timeout' => 5]])), true);
$filter = rawurlencode(json_encode(["label" => ["com.docker.compose.project=" . (getenv("PROJECT") ?: "cms-scalable")]]));
$list = $get("/containers/json?filters=$filter") ?? [];
// Ask for all containers at once.
$multi = curl_multi_init(); $handles = [];
foreach ($list as $c) {
    $h = curl_init("$api/containers/{$c['Id']}/stats?stream=false&one-shot=true");
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
    curl_multi_add_handle($multi, $h); $handles[] = [$c, $h];
}
do { curl_multi_exec($multi, $running); curl_multi_select($multi, 1); } while ($running > 0);
$rows = ['cpu' => [], 'mem' => [], 'limit' => [], 'rx' => [], 'tx' => []];
foreach ($handles as [$c, $h]) {
    $s = json_decode((string) curl_multi_getcontent($h), true);
    if (!is_array($s) || !isset($s['memory_stats']['usage'])) continue;
    $label = sprintf('name="%s",service="%s"', ltrim($c['Names'][0], '/'), $c['Labels']['com.docker.compose.service'] ?? '');
    $m = $s['memory_stats'];
    $rows['cpu'][] = "{" . $label . "} " . ($s['cpu_stats']['cpu_usage']['total_usage'] / 1e9);
    $rows['mem'][] = "{" . $label . "} " . ($m['usage'] - ($m['stats']['inactive_file'] ?? 0));
    $rows['limit'][] = "{" . $label . "} " . ($m['limit'] ?? 0);
    $rx = $tx = 0; foreach ($s['networks'] ?? [] as $n) { $rx += $n['rx_bytes']; $tx += $n['tx_bytes']; }
    $rows['rx'][] = "{" . $label . "} $rx"; $rows['tx'][] = "{" . $label . "} $tx";
}
foreach ([['cpu', 'container_cpu_usage_seconds_total', 'counter'], ['mem', 'container_memory_working_set_bytes', 'gauge'],
          ['limit', 'container_spec_memory_limit_bytes', 'gauge'], ['rx', 'container_network_receive_bytes_total', 'counter'],
          ['tx', 'container_network_transmit_bytes_total', 'counter']] as [$k, $metric, $type]) {
    echo "# TYPE $metric $type\n";
    foreach ($rows[$k] as $r) echo $metric . $r . "\n";
}
