<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
    <title>Pase de Cita {{ $cita['codCit'] }} | {{ config('clinic.identity.name', config('app.name')) }}</title>
    <style>
        :root {
            --bg: #e4e9ee;
            --card: #f5f7fa;
            --header: #e8eff6;
            --ink: #122336;
            --muted: #43576b;
            --border-blue: #8da9c4;
            --border-soft: #b8cadb;
            --brand: #1d5fa7;
            --ok-bg: #def1e8;
            --ok-ink: #136442;
            --ok-border: #86c3a8;
            --warn-bg: #faf0d7;
            --warn-ink: #854806;
            --warn-border: #dbb462;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #0e131b;
                --card: #1a2230;
                --header: #1f2a3c;
                --ink: #e8eff7;
                --muted: #9eb2c8;
                --border-blue: #3b587a;
                --border-soft: #2a3e57;
                --brand: #4c95ea;
                --ok-bg: #132d23;
                --ok-ink: #5ad49d;
                --ok-border: #286048;
                --warn-bg: #302411;
                --warn-ink: #f3be5c;
                --warn-border: #6b4f1f;
            }
        }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px 16px; background: var(--bg); color: var(--ink); font-family: 'Instrument Sans', system-ui, -apple-system, sans-serif; line-height: 1.5; }
        .card { max-width: 460px; margin: 0 auto; background: var(--card); border: 1px solid var(--border-blue); border-top: 4px solid var(--brand); border-radius: 10px; overflow: hidden; }
        .card-head { padding: 20px 24px; background: var(--header); border-bottom: 1px solid var(--border-soft); }
        .badge { display: inline-block; padding: 4px 12px; border-radius: 6px; border: 1px solid var(--ok-border); font-size: 13px; font-weight: 600; background: var(--ok-bg); color: var(--ok-ink); }
        .badge.warn { background: var(--warn-bg); color: var(--warn-ink); border-color: var(--warn-border); }
        h1 { margin: 12px 0 4px; font-size: 21px; letter-spacing: -0.02em; }
        .code { font-size: 14px; color: var(--brand); font-weight: 700; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        .card-body { padding: 8px 24px 20px; }
        .row { display: flex; justify-content: space-between; gap: 12px; padding: 12px 0; border-bottom: 1px solid var(--border-soft); font-size: 14px; font-variant-numeric: tabular-nums; }
        .row:last-child { border-bottom: 0; }
        .label { color: var(--muted); }
        .val { font-weight: 600; text-align: right; }
    </style>
</head>
<body>
    <div class="card">
        <div class="card-head">
            <span class="badge {{ $cita['estado'] !== 'Confirmada' || $cita['esVencida'] ? 'warn' : '' }}">
                {{ $cita['esVencida'] && $cita['estado'] === 'Confirmada' ? 'Cita vencida' : $cita['estado'] }}
            </span>
            <h1>Pase de Cita Médica</h1>
            <div class="code">Código: {{ $cita['codCit'] }}</div>
        </div>
        <div class="card-body">
            <div class="row"><span class="label">Paciente</span><span class="val">{{ $cita['nombrePaciente'] }}</span></div>
            @if(!empty($cita['ci']))
            <div class="row"><span class="label">CI</span><span class="val">{{ $cita['ci'] }}</span></div>
            @endif
            <div class="row"><span class="label">Especialidad</span><span class="val">{{ $cita['nombreEspecialidad'] }}</span></div>
            <div class="row"><span class="label">Médico</span><span class="val">{{ $cita['nombreMedico'] }}</span></div>
            <div class="row"><span class="label">Fecha</span><span class="val">{{ $cita['fecha'] }}</span></div>
            <div class="row"><span class="label">Horario</span><span class="val">{{ substr($cita['horaInicio'], 0, 5) }} - {{ substr($cita['horaFin'], 0, 5) }}</span></div>
        </div>
    </div>
</body>
</html>
