<?php

namespace App\Console\Commands;

use App\Http\Controllers\Agenda\AgendaController;
use App\Http\Controllers\WhatsappController;
use App\Models\AgendamentoModel;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

// Espelho do teste:lembrete para a confirmação enviada no ato do agendamento.
// Serve para conferir, num número de teste, que os parâmetros seguem sendo aceitos
// pela Meta: o template confirmacao_agendamento vem da Utility Template Library e
// tem limite de 30 caracteres por parâmetro (WhatsappController::PARAM_TEXTO_MAX).
class TestarConfirmacao extends Command
{
    protected $signature   = 'teste:confirmacao {numero : Número WhatsApp de destino (com DDI, ex: 5511999999999)} {--agendamento= : ID do agendamento; se omitido, usa o próximo do sistema}';
    protected $description = 'Envia o template confirmacao_agendamento (confirmação do agendamento) para um número de teste';

    public function handle(): int
    {
        $phoneId = env('PHONE_NUMBER_ID');
        $numero  = preg_replace('/\D/', '', $this->argument('numero'));

        if (!$phoneId) {
            $this->error('PHONE_NUMBER_ID não configurado no .env');
            return 1;
        }

        if (strlen($numero) <= 11) {
            $numero = '55' . $numero;
        }

        $agendamentoId = $this->option('agendamento');

        if ($agendamentoId) {
            $agendamento = AgendamentoModel::with(['user', 'servico', 'creditoServico.servico'])->find($agendamentoId);
            if (!$agendamento) {
                $this->error("Agendamento #{$agendamentoId} não encontrado.");
                return 1;
            }
        } else {
            $agendamento = AgendamentoModel::with(['user', 'servico', 'creditoServico.servico'])
                ->where('data_inicio', '>', now())
                ->orderBy('data_inicio')
                ->first();

            if (!$agendamento) {
                $this->error('Nenhum agendamento futuro encontrado. Use --agendamento=ID para forçar um.');
                return 1;
            }
        }

        // Mesmos parâmetros que AgendaController::notificarWhatsApp() envia ao cliente.
        $parametros = AgendaController::parametrosConfirmacao($agendamento, false);
        $limite     = WhatsappController::PARAM_TEXTO_MAX;

        $data = Carbon::parse($agendamento->data_inicio)->locale('pt_BR')->translatedFormat('d/m/Y H:i');

        $this->line('');
        $this->info('Template    : confirmacao_agendamento');
        $this->line("Destino     : {$numero}");
        $this->line("Agendamento : #{$agendamento->id} — {$data}");
        $this->line("Parâmetros  : limite de {$limite} caracteres cada");
        foreach ($parametros as $i => $p) {
            $ok = mb_strlen($p['text']) <= $limite ? 'OK' : 'EXCEDE O LIMITE';
            $this->line('  ' . ($i + 1) . ". [{$ok}, " . mb_strlen($p['text']) . "] {$p['text']}");
        }
        $this->line('');

        $resultado = WhatsappController::enviarModelo($phoneId, $numero, 'confirmacao_agendamento', $parametros);

        if (isset($resultado['erro'])) {
            $this->error('Falha: ' . ($resultado['msg'] ?? 'Erro desconhecido'));
            return 1;
        }

        $this->info('Confirmação enviada com sucesso!');
        return 0;
    }
}
