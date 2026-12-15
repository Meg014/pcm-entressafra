<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\ConsolidacaoMoenda;
use App\Service\PeriodoContexto;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

class ConsolidarMoendaCommand extends Command
{
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Ativa a composição do caderno MOENDA 2026/2027 na data aprovada.')
            ->addOption('usuario',['required'=>true,'help'=>'ID do ADMIN_PCM responsável'])
            ->addOption('entressafra',['required'=>true,'help'=>'ID da entressafra'])
            ->addOption('caderno',['required'=>true,'help'=>'ID do caderno MOENDA'])
            ->addOption('vigencia',['required'=>true,'help'=>'Data aprovada (AAAA-MM-DD)'])
            ->addOption('incorporar-006539',['boolean'=>true,'help'=>'Correspondência aprovada para 005812'])
            ->addOption('incorporar-005952',['boolean'=>true,'help'=>'Correspondência aprovada para 005950']);
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        try {
            foreach (['usuario','entressafra','caderno'] as $key) {
                if (!ctype_digit((string)$args->getOption($key)) || (int)$args->getOption($key)<1) {
                    throw new \DomainException("ID inválido: $key");
                }
            }
            $season=(int)$args->getOption('entressafra');
            PeriodoContexto::set($season);
            ConsolidacaoMoenda::ativar((int)$args->getOption('usuario'),$season,(int)$args->getOption('caderno'),
                (string)$args->getOption('vigencia'),(bool)$args->getOption('incorporar-006539'),(bool)$args->getOption('incorporar-005952'));
            $io->success('Consolidação da MOENDA ativa.');
            return self::CODE_SUCCESS;
        } catch (\DomainException $error) {
            $io->err($error->getMessage());
            return self::CODE_ERROR;
        } finally {
            PeriodoContexto::set(null);
        }
    }
}
