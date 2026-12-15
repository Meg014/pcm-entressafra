<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateConsolidacaoMoenda extends BaseMigration
{
    public function change(): void
    {
        $this->table('moenda_consolidacoes')
            ->addColumn('entressafra_id', 'integer')
            ->addColumn('caderno_id', 'integer')
            ->addColumn('area_id', 'integer')
            ->addColumn('usuario_id', 'integer')
            ->addColumn('vigencia', 'date')
            ->addColumn('memoria', 'text')
            ->addColumn('created', 'datetime')
            ->addIndex(['entressafra_id'], ['unique' => true])
            ->addForeignKey('entressafra_id', 'entressafras', 'id')
            ->addForeignKey('caderno_id', 'cadernos', 'id')
            ->addForeignKey('area_id', 'areas_fabrica', 'id')
            ->addForeignKey('usuario_id', 'usuarios', 'id')
            ->create();
        $this->table('moenda_membros')
            ->addColumn('consolidacao_id', 'integer')
            ->addColumn('atividade_id', 'integer')
            ->addColumn('principal_id', 'integer')
            ->addColumn('caderno_anterior', 'integer', ['null' => true])
            ->addColumn('area_anterior', 'integer', ['null' => true])
            ->addColumn('peso', 'integer')
            ->addColumn('soma', 'decimal', ['precision' => 10, 'scale' => 2])
            ->addIndex(['atividade_id'], ['unique' => true])
            ->addForeignKey('atividade_id', 'atividades', 'id')
            ->addForeignKey('principal_id', 'atividades', 'id')
            ->addForeignKey('consolidacao_id', 'moenda_consolidacoes', 'id')
            ->create();
    }
}
