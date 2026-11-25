<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Conferência com o Acessórias (§6c): nos dias úteis, nos horários de dp.acessorias.horarios
// (ACESSORIAS_HORARIOS, padrão 07:00,12:00,17:00 — decisão de 25/11/2026), só leitura, competências abertas.
// --agendado: o próprio comando pula feriados da tabela feriados (weekdays() já tira sábado e domingo).
// Horário inválido derrubaria o agendador inteiro (->at() lança exceção): é descartado com aviso no log;
// se nenhum sobrar, usa 07:00.
$horariosAcessorias = [];
foreach (explode(',', (string) config('dp.acessorias.horarios', '07:00,12:00,17:00')) as $horario) {
    $horario = trim($horario);
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $horario) === 1) {
        $horariosAcessorias[$horario] = $horario;
    } else {
        Log::warning('ACESSORIAS_HORARIOS com horário inválido (use HH:MM, 00:00 a 23:59, separados por vírgula); ignorado.', ['valor' => mb_substr($horario, 0, 20)]);
    }
}
if ($horariosAcessorias === []) {
    $horariosAcessorias = ['07:00' => '07:00'];
}

foreach ($horariosAcessorias as $horario) {
    Schedule::command('dp:conferir-acessorias --agendado')
        ->weekdays()
        ->at($horario)
        ->timezone('America/Sao_Paulo')
        ->withoutOverlapping(120);
}
