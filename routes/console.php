<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Conferência com o Acessórias (§6c): 1×/dia útil nas competências abertas, só leitura.
// Horário a confirmar pela coordenação (config dp.acessorias.horario / ACESSORIAS_HORARIO).
// --agendado: o próprio comando pula feriados da tabela feriados (weekdays() já tira sábado e domingo).
// Horário inválido derrubaria o agendador inteiro (->at() lança exceção): usa 07:00 e avisa no log.
$horarioAcessorias = trim((string) config('dp.acessorias.horario', '07:00'));
if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $horarioAcessorias) !== 1) {
    Log::warning('ACESSORIAS_HORARIO inválido (use HH:MM, 00:00 a 23:59); usando 07:00.', ['valor' => mb_substr($horarioAcessorias, 0, 20)]);
    $horarioAcessorias = '07:00';
}

Schedule::command('dp:conferir-acessorias --agendado')
    ->weekdays()
    ->at($horarioAcessorias)
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping(120);
