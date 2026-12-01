<?php

declare(strict_types=1);

$reportPath = $argv[1] ?? '';
$minimum = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 100],
]);
$scope = $argv[3] ?? 'reservas';

if ($minimum === false || !in_array($scope, ['reservas', 'global'], true) || !is_readable($reportPath)) {
    fwrite(STDERR, "Se requiere un Clover legible, un umbral entre 1 y 100 y un alcance válido.\n");
    exit(2);
}

$report = simplexml_load_file($reportPath, SimpleXMLElement::class, LIBXML_NONET);
if ($report === false || !isset($report->project->metrics)) {
    fwrite(STDERR, "El reporte Clover no tiene métricas del proyecto.\n");
    exit(2);
}

function countLines(SimpleXMLElement $metrics): array
{
    $total = filter_var((string) $metrics['statements'], FILTER_VALIDATE_INT);
    $covered = filter_var((string) $metrics['coveredstatements'], FILTER_VALIDATE_INT);
    if ($total === false || $covered === false || $covered < 0 || $covered > $total) {
        fwrite(STDERR, "El reporte Clover tiene métricas de línea inválidas.\n");
        exit(2);
    }
    return [$covered, $total];
}

function enforceMinimum(string $scope, int $covered, int $lines, int $minimum): void
{
    if ($lines === 0) {
        fwrite(STDERR, "El alcance de cobertura está vacío.\n");
        exit(2);
    }
    printf("Puerta de cobertura (%s): %.2f%% (%d/%d); mínimo %d%%.\n",
        $scope, 100 * $covered / $lines, $covered, $lines, $minimum);
    if (100 * $covered < $minimum * $lines) {
        fwrite(STDERR, "La cobertura de líneas está por debajo del umbral.\n");
        exit(1);
    }
}

[$globalCovered, $globalLines] = countLines($report->project->metrics);
if ($globalLines === 0) {
    fwrite(STDERR, "El reporte Clover no contiene líneas ejecutables.\n");
    exit(2);
}

printf("Cobertura global de app/: %.2f%% (%d/%d).\n", 100 * $globalCovered / $globalLines, $globalCovered, $globalLines);
if ($scope === 'global') {
    enforceMinimum($scope, $globalCovered, $globalLines, $minimum);
    exit(0);
}

// Flujos de citas y turnos, desde sus controladores hasta sus servicios y reglas.
$files = array_fill_keys([
    'app/Http/Controllers/AppointmentController.php',
    'app/Http/Controllers/PublicBookingController.php',
    'app/Http/Controllers/TurnController.php',
    'app/Models/Appointment.php',
    'app/Models/ReservationStatusEvent.php',
    'app/Models/Turn.php',
    'app/Services/AttendanceAutomation.php',
    'app/Services/AttendanceVerificationService.php',
    'app/Services/BusinessHours.php',
    'app/Services/ClientBookingActions.php',
    'app/Services/TurnQueueService.php',
    'app/Services/TurnService.php',
    'app/Services/WhatsApp/BookingMessenger.php',
    'app/Support/AppointmentMessages.php',
    'app/Support/AttendanceConfirmation.php',
    'app/Support/ClientServiceAccess.php',
    'app/Support/ReservationStatusHistory.php',
    'app/Support/ServiceTimeline.php',
    'app/Support/TurnSchedule.php',
], true);

$covered = 0;
$lines = 0;
foreach ($report->xpath('/coverage/project//file') as $file) {
    $path = (string) $file['name'];
    $appPosition = strrpos($path, '/app/');
    $relative = $appPosition === false ? $path : substr($path, $appPosition + 1);
    if (!isset($files[$relative])) {
        continue;
    }
    [$fileCovered, $fileLines] = countLines($file->metrics);
    $covered += $fileCovered;
    $lines += $fileLines;
    unset($files[$relative]);
}

if ($files !== []) {
    fwrite(STDERR, 'Faltan archivos del flujo de reservas en Clover: '.implode(', ', array_keys($files))."\n");
    exit(2);
}
enforceMinimum($scope, $covered, $lines, $minimum);
