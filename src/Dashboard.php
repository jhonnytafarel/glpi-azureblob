<?php

/**
 * -------------------------------------------------------------------------
 * azureblob plugin for GLPI
 * -------------------------------------------------------------------------
 * Dashboard page: upload totals, mirrored MB, recent uploads, per-day chart
 * and the Mirror cron status.
 * -------------------------------------------------------------------------
 * @license MIT
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Azureblob;

use Html;

final class Dashboard
{
    public static function show(): void
    {
        $data = Hook::getDashboardData();
        $e = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES);

        // --- Cards ---
        echo '<div class="row row-cols-1 row-cols-md-4 g-3 mb-4">';

        // Enviados (done)
        echo '<div class="col"><div class="card border-success"><div class="card-body text-center">';
        echo '<div class="display-5 text-success">' . (int) $data['done'] . '</div>';
        echo '<small class="text-muted">' . $e(__('Enviados', 'azureblob')) . '</small>';
        echo '</div></div></div>';

        // Na fila (pending)
        echo '<div class="col"><div class="card border-warning"><div class="card-body text-center">';
        echo '<div class="display-5 text-warning">' . (int) $data['pending'] . '</div>';
        echo '<small class="text-muted">' . $e(__('Na fila', 'azureblob')) . '</small>';
        echo '</div></div></div>';

        // Erros
        echo '<div class="col"><div class="card border-danger"><div class="card-body text-center">';
        echo '<div class="display-5 text-danger">' . (int) $data['errors'] . '</div>';
        echo '<small class="text-muted">' . $e(__('Erros', 'azureblob')) . '</small>';
        echo '</div></div></div>';

        // Total enviado
        echo '<div class="col"><div class="card border-primary"><div class="card-body text-center">';
        echo '<div class="display-5 text-primary">' . $e(self::formatBytes($data['total_bytes'])) . '</div>';
        echo '<small class="text-muted">' . $e(__('Total enviado', 'azureblob')) . '</small>';
        echo '</div></div></div>';

        echo '</div>';

        // --- Envios por dia (ECharts) ---
        if ($data['per_day'] !== []) {
            echo '<div class="card mb-4"><div class="card-body">';
            echo '<h4 class="card-title">' . $e(__('Envios por dia (últimos 30 dias)', 'azureblob')) . '</h4>';
            echo '<div id="azb-chart" style="height:300px;"></div>';
            echo '</div></div>';
        }

        // --- Últimos enviados + Cron ---
        echo '<div class="row g-3 mb-4">';

        // Tabela últimos enviados
        echo '<div class="col-md-8">';
        echo '<div class="card"><div class="card-body">';
        echo '<h4 class="card-title">' . $e(__('Últimos enviados', 'azureblob')) . '</h4>';
        if ($data['last'] === []) {
            echo '<p class="text-muted">' . $e(__('Nenhum arquivo enviado ainda.', 'azureblob')) . '</p>';
        } else {
            echo '<div class="table-responsive"><table class="table table-sm table-striped mb-0">';
            echo '<thead><tr>';
            echo '<th>' . $e(__('Arquivo', 'azureblob')) . '</th>';
            echo '<th>' . $e(__('Tamanho', 'azureblob')) . '</th>';
            echo '<th>' . $e(__('Data', 'azureblob')) . '</th>';
            echo '<th></th>';
            echo '</tr></thead><tbody>';
            foreach ($data['last'] as $row) {
                $blob = (string) ($row['blob_name'] ?? '');
                $url  = (string) ($row['url'] ?? '');
                $size = (int) ($row['size'] ?? 0);
                $date = (string) ($row['date_creation'] ?? '');
                echo '<tr>';
                echo '<td>' . $e(basename($blob)) . '</td>';
                echo '<td>' . $e(self::formatBytes($size)) . '</td>';
                echo '<td class="text-nowrap">' . $e($date) . '</td>';
                echo '<td class="text-end">';
                if ($url !== '') {
                    echo '<a href="' . $e($url) . '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" title="' . $e(__('Abrir no Azure', 'azureblob')) . '">';
                    echo '<i class="ti ti-external-link"></i></a>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div></div></div>';

        // Status do cron Mirror
        echo '<div class="col-md-4">';
        echo '<div class="card"><div class="card-body">';
        echo '<h4 class="card-title">' . $e(__('Cron — Mirror', 'azureblob')) . '</h4>';
        $cron = $data['cron'];
        if ($cron === null) {
            echo '<p class="text-muted">' . $e(__('Tarefa não encontrada.', 'azureblob')) . '</p>';
        } else {
            $stateLabel = match ((int) $cron['state']) {
                0 => ['text' => __('Aguardando', 'azureblob'), 'class' => 'bg-secondary'],
                1 => ['text' => __('Em execução', 'azureblob'), 'class' => 'bg-success'],
                2 => ['text' => __('Desativado', 'azureblob'), 'class' => 'bg-danger'],
                default => ['text' => __('Desconhecido', 'azureblob'), 'class' => 'bg-secondary'],
            };
            echo '<p>';
            echo '<span class="badge ' . $stateLabel['class'] . '">' . $e($stateLabel['text']) . '</span>';
            echo '</p>';

            if ($cron['lastrun'] !== null && $cron['lastrun'] !== '') {
                echo '<p class="mb-1"><small class="text-muted">' . $e(__('Última execução', 'azureblob')) . ': ';
                echo $e($cron['lastrun']) . '</small></p>';
                try {
                    $next = (new \DateTimeImmutable($cron['lastrun']))
                        ->add(new \DateInterval('PT' . ((int) $cron['frequency']) . 'S'));
                    echo '<p class="mb-1"><small class="text-muted">' . $e(__('Próxima', 'azureblob')) . ': ';
                    echo $e($next->format('Y-m-d H:i:s')) . '</small></p>';
                } catch (\Throwable) {
                    // ignore malformed date
                }
            } else {
                echo '<p><small class="text-muted">' . $e(__('Nunca executado.', 'azureblob')) . '</small></p>';
            }

            $cronUrl = Html::getPrefixedUrl('/front/crontask.form.php?id=' . ((int) $cron['id']));
            echo '<a href="' . $e($cronUrl) . '" class="btn btn-sm btn-outline-primary">';
            echo '<i class="ti ti-clock me-1"></i>' . $e(__('Ver cron completo', 'azureblob'));
            echo '</a>';
        }
        echo '</div></div></div>';

        echo '</div>'; // end row

        // --- ECharts init ---
        if ($data['per_day'] !== []) {
            $echartsUrl = Html::getPrefixedUrl('/public/lib/echarts.min.js');
            echo '<script src="' . $e($echartsUrl) . '"></script>';
            echo '<script>';
            echo 'document.addEventListener("DOMContentLoaded",function(){';
            echo 'var c=echarts.init(document.getElementById("azb-chart"));';
            echo 'c.setOption({';
            echo 'tooltip:{trigger:"axis"},';
            echo 'xAxis:{type:"category",data:' . json_encode(array_keys($data['per_day'])) . ',axisLabel:{rotate:45}},';
            echo 'yAxis:{type:"value",minInterval:1},';
            echo 'series:[{type:"bar",data:' . json_encode(array_values($data['per_day'])) . ',itemStyle:{color:"#0d6efd"}}],';
            echo 'grid:{left:"3%",right:"4%",bottom:"15%",containLabel:true}';
            echo '});';
            echo 'window.addEventListener("resize",function(){c.resize();});';
            echo '});';
            echo '</script>';
        }
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes === 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = (int) floor(log($bytes, 1024));
        $i = min($i, count($units) - 1);
        return round($bytes / (1024 ** $i), 1) . ' ' . $units[$i];
    }
}
