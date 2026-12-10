<?php

use App\Http\Controllers\Agenda\AgendaController;
use App\Http\Controllers\WhatsappController;
use App\Models\AgendamentoModel;
use App\Models\CreditoServico;
use App\Models\ServicosModel;
use App\Models\User;
use Carbon\Carbon;

/*
| confirmacao_agendamento e confirmacao_reagendamento vêm da Utility Template
| Library da Meta: parâmetro de texto com mais de 30 caracteres é recusado no envio
| com "(#100) Invalid parameter" e o cliente fica sem a mensagem. Entre 29/10 e
| 10/12/2026 TODA confirmação de novembro/dezembro falhou por causa disso.
*/

pest()->extend(Tests\TestCase::class);

// Agendamento montado em memória (sem banco) com as relações que o envio usa.
function agendamentoEmMemoria(string $inicio, string $nome = 'Ana Castro', string $servico = 'Atendimento Nutricional', ?array $pacote = null): AgendamentoModel
{
    $agendamento                 = new AgendamentoModel();
    $agendamento->id             = 1060;
    $agendamento->servico_id     = 15;
    $agendamento->data_inicio    = Carbon::parse($inicio);

    $servicoModel                = new ServicosModel();
    $servicoModel->id            = 15;
    $servicoModel->descricao     = $servico;

    $agendamento->setRelation('user', new User(['name' => $nome]));
    $agendamento->setRelation('servico', $servicoModel);
    $agendamento->setRelation('creditoServico', null);

    if ($pacote) {
        $credito              = new CreditoServico();
        $credito->id          = 7;
        $credito->servico_id  = $pacote['servico_id'] ?? 15;
        $credito->quantidade  = $pacote['quantidade'];

        $servicoDoPacote          = new ServicosModel();
        $servicoDoPacote->id      = $credito->servico_id;
        $servicoDoPacote->descricao = $pacote['servico'] ?? $servico;
        $credito->setRelation('servico', $servicoDoPacote);

        // Consultas já registradas no pacote, incluindo esta (id 1060).
        $anteriores = collect(range(1060 - ($pacote['ordinal'] - 1), 1060))
            ->map(function ($id) {
                $a    = new AgendamentoModel();
                $a->id = $id;
                return $a;
            });
        $credito->setRelation('agendamentos', $anteriores);

        $agendamento->setRelation('creditoServico', $credito);
    }

    return $agendamento;
}

// Textos dos parâmetros de um agendamento novo (confirmacao_agendamento):
// [nome, data+hora, serviço, número de confirmação].
function textosDaConfirmacao(AgendamentoModel $agendamento): array
{
    return array_map(fn (array $p) => $p['text'], AgendaController::parametrosConfirmacao($agendamento, false));
}

describe('WhatsappController::paramLimitado', function () {
    it('mantém intacto o texto que já cabe', function () {
        expect(WhatsappController::paramLimitado('Atendimento Nutricional'))->toBe('Atendimento Nutricional')
            ->and(WhatsappController::paramLimitado(str_repeat('a', 30)))->toBe(str_repeat('a', 30));
    });

    it('deixa o texto em uma linha só, sem espaços repetidos', function () {
        expect(WhatsappController::paramLimitado(" Ana\n\nCarol\tSilva "))->toBe('Ana Carol Silva')
            ->and(WhatsappController::paramLimitado("Ana\u{00A0}Carol"))->toBe('Ana Carol');
    });

    it('corta com reticências sem passar do limite', function () {
        $texto = WhatsappController::paramLimitado(str_repeat('a', 31));

        expect(mb_strlen($texto))->toBe(30)
            ->and($texto)->toBe(str_repeat('a', 29) . '…');
    });

    it('recua para a última palavra em vez de deixar um pedaço dela no fim', function () {
        expect(WhatsappController::paramLimitado('Maria Aparecida de Souza Fernandes'))->toBe('Maria Aparecida de Souza…');
    });

    it('conta caracteres acentuados como um só e não quebra o UTF-8', function () {
        $trinta  = str_repeat('á', 30);
        $cortado = WhatsappController::paramLimitado(str_repeat('á', 35) . 'ç');

        expect(WhatsappController::paramLimitado($trinta))->toBe($trinta)
            ->and(mb_strlen($cortado))->toBeLessThanOrEqual(30)
            ->and(mb_check_encoding($cortado, 'UTF-8'))->toBeTrue()
            ->and($cortado)->toEndWith('…');
    });
});

describe('confirmação de agendamento (confirmacao_agendamento)', function () {
    it('manda 4 parâmetros de texto: nome, data+hora, serviço e número', function () {
        $parametros = AgendaController::parametrosConfirmacao(agendamentoEmMemoria('2026-12-15 14:00:00'), false);

        expect($parametros)->toHaveCount(4)
            ->and($parametros[0])->toBe(['type' => 'text', 'text' => 'Ana Castro'])
            ->and($parametros[1])->toBe(['type' => 'text', 'text' => '15 de dez de 2026 às 14:00'])
            ->and($parametros[2])->toBe(['type' => 'text', 'text' => 'Atendimento Nutricional'])
            ->and($parametros[3])->toBe(['type' => 'text', 'text' => '1060']);
    });

    it('mantém todos os parâmetros no limite da Meta em qualquer dia do ano', function () {
        // Por extenso, fev/set/nov/dez passam de 30 e a Meta recusava o mês inteiro.
        $maiores = [];

        foreach (range(1, 12) as $mes) {
            foreach ([1, 9, 10, 28] as $dia) {
                foreach (['08:00', '14:30', '19:00'] as $hora) {
                    $textos = textosDaConfirmacao(agendamentoEmMemoria("2027-{$mes}-{$dia} {$hora}:00"));

                    foreach ($textos as $i => $texto) {
                        $maiores[$i] = max($maiores[$i] ?? 0, mb_strlen($texto));
                    }
                }
            }
        }

        expect(max($maiores))->toBeLessThanOrEqual(WhatsappController::PARAM_TEXTO_MAX);
    });

    it('usa o mês abreviado na data', function () {
        expect(textosDaConfirmacao(agendamentoEmMemoria('2026-11-03 09:00:00'))[1])->toBe('03 de nov de 2026 às 09:00');
    });

    it('não altera nome e serviço que já cabem', function () {
        $textos = textosDaConfirmacao(agendamentoEmMemoria(
            '2026-12-15 14:00:00',
            'Procedimento de Suplementação',
            'Procedimento de Suplementação',
        ));

        expect($textos[0])->toBe('Procedimento de Suplementação')
            ->and($textos[2])->toBe('Procedimento de Suplementação');
    });

    it('encurta o nome do cliente quando é longo', function () {
        $nome = textosDaConfirmacao(agendamentoEmMemoria('2026-12-15 14:00:00', 'Maria Aparecida de Souza Fernandes'))[0];

        expect($nome)->toBe('Maria Aparecida de Souza…')
            ->and(mb_strlen($nome))->toBeLessThanOrEqual(30);
    });

    it('cabe com os serviços reais que passavam do limite', function (string $servico, string $esperado) {
        expect(textosDaConfirmacao(agendamentoEmMemoria('2026-12-15 14:00:00', 'Ana Castro', $servico))[2])->toBe($esperado);
    })->with([
        'consulta do pacote (32)'   => ['Consulta Pacote de Emagrecimento', 'Consulta Pacote Emagrecimento'],
        'sessão avulsa (32)'        => ['Pacote de Emagrecimento (avulso)', 'Pacote Emagrecimento (avulso)'],
        'pacote simples'            => ['Pacote de Emagrecimento', 'Pacote de Emagrecimento'],
        'com 29 caracteres'         => ['Procedimento de Suplementação', 'Procedimento de Suplementação'],
        'sem "de" e sem sufixo (45)' => ['Avaliação Corporal Completa com Bioimpedância', 'Avaliação Corporal Completa…'],
    ]);

    it('mostra a posição no pacote sem perder o limite', function (array $pacote, string $esperado) {
        $textos = textosDaConfirmacao(agendamentoEmMemoria('2026-12-15 14:00:00', 'Ana Castro', 'Pacote de Emagrecimento', $pacote));

        expect($textos[2])->toBe($esperado)
            ->and(mb_strlen($textos[2]))->toBeLessThanOrEqual(30);
    })->with([
        '2ª de 5'   => [['quantidade' => 5, 'ordinal' => 2], 'Pacote de Emagrecimento (2/5)'],
        '10ª de 18' => [['quantidade' => 18, 'ordinal' => 10], 'Pacote Emagrecimento (10/18)'],
        'pacote único (1/1)' => [['quantidade' => 1, 'ordinal' => 1], 'Pacote de Emagrecimento'],
    ]);

    it('cabe no cenário real de dezembro: nome longo + dezembro + sessão avulsa', function () {
        $textos = textosDaConfirmacao(agendamentoEmMemoria('2026-12-15 14:00:00', 'Maria Aparecida de Souza Fernandes', 'Pacote de Emagrecimento (avulso)'));

        expect($textos)->toBe(['Maria Aparecida de Souza…', '15 de dez de 2026 às 14:00', 'Pacote Emagrecimento (avulso)', '1060'])
            ->and(array_map(fn ($t) => mb_strlen($t) <= 30, $textos))->toBe([true, true, true, true]);
    });
});

describe('aviso de reagendamento (confirmacao_reagendamento)', function () {
    it('manda nome, nome comercial, data e hora, todos no limite', function () {
        $parametros = AgendaController::parametrosConfirmacao(agendamentoEmMemoria('2026-12-15 14:00:00', 'Maria Aparecida de Souza Fernandes'), true);
        $textos     = array_map(fn (array $p) => $p['text'], $parametros);

        expect($parametros)->toHaveCount(4)
            ->and($textos[0])->toBe('Maria Aparecida de Souza…')
            ->and($textos[1])->toBe(env('WHATSAPP_NOME_COMERCIAL') ?? config('app.name'))
            ->and($textos[2])->toBe('15 de dezembro de 2026')
            ->and($textos[3])->toBe('14:00')
            ->and(array_map(fn ($t) => mb_strlen($t) <= 30, $textos))->toBe([true, true, true, true]);
    });
});
