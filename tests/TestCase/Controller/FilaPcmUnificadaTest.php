<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller;

use App\Service\{Access,Activities,TimeEntries,Insumos,FilaPcm,PeriodoContexto};
use App\Test\Support\{FakeTotvs,CompletedOrder};
use Cake\TestSuite\{TestCase,IntegrationTestTrait};

class FilaPcmUnificadaTest extends TestCase
{
    use IntegrationTestTrait;
    private int $admin;private int $pcm;private int $responsible;private int $season;private array $activities=[];

    protected function setUp(): void
    {
        parent::setUp();PeriodoContexto::set(null);
        $db=Access::table('Apontamentos')->getConnection();
        if ($db->getDriver() instanceof \Cake\Database\Driver\Postgres) {
            $schema=$db->execute('SELECT current_schema()')->fetch()[0];
            if ($schema!==getenv('PCM_CANCEL_API_TEST_SCHEMA') || !preg_match('/^pcm_cancel_api_test_[a-f0-9]{16}$/D',$schema)) {
                throw new \RuntimeException('Os testes PostgreSQL exigem o schema descartável do verificador de cancelamento.');
            }
            // TRUNCATE only disposable fixtures; DELETE is forbidden by history immutability triggers.
            $names=$db->execute("SELECT tablename FROM pg_tables WHERE schemaname=? AND tablename<>'phinxlog'",[$schema])->fetchAll('assoc');
            $quoted=array_map(static fn(array $r):string=>'"'.$schema.'"."'.str_replace('"','""',$r['tablename']).'"',$names);
            if ($quoted) {$db->execute('TRUNCATE TABLE '.implode(',',$quoted).' RESTART IDENTITY CASCADE');}
        }
        foreach(['Auditorias','Insumos','EvolucaoPesos','EvolucaoMetas','EvolucaoRegistros','EvolucaoLotes','EvolucaoVersoes','CalendariosOperacionais','EvolucaoSemanas','VinculosItens','VinculosLotes','Apontamentos','Atividades','PendenciasOrdens','PendenciasConsultas','UsuariosSetores','Usuarios','Cadernos','Setores','AreasFabrica','Entressafras'] as $alias)Access::table($alias)->deleteAll([]);
        $now=gmdate('Y-m-d H:i:s');$t=Access::table('Usuarios');
        foreach(['admin'=>'ADMIN_PCM','pcm'=>'PCM','responsible'=>'RESPONSAVEL_SETOR'] as $property=>$role){
            $this->$property=(int)$t->saveOrFail(Access::entity($t,['nome'=>$role,'login'=>'fila-'.$property,'senha_hash'=>password_hash('Teste-2026!',PASSWORD_DEFAULT),'perfil'=>$role,'ativo'=>true,'computador_operacional'=>$property==='responsible','created'=>$now,'modified'=>$now]))->id;
        }
        $t=Access::table('Entressafras');$this->season=(int)$t->saveOrFail($t->newEntity(['nome'=>'2026/2027','data_inicio'=>'2026-09-01','data_fim'=>'2027-04-30','status'=>'ativa']))->id;
        $t=Access::table('AreasFabrica');$area=$t->saveOrFail(Access::entity($t,['nome'=>'MOENDA','entressafra_id'=>$this->season]));
        $t=Access::table('Setores');$sector=$t->saveOrFail($t->newEntity(['nome'=>'Mecânica','ativo'=>true,'area_totvs'=>'A0','filial_totvs'=>'01']));
        $t=Access::table('UsuariosSetores');$t->saveOrFail(Access::entity($t,['usuario_id'=>$this->responsible,'setor_id'=>$sector->id]));
        $t=Access::table('Cadernos');$book=$t->saveOrFail($t->newEntity(['nome'=>'Caderno Moenda','entressafra_id'=>$this->season,'setor_id'=>$sector->id,'area_curva_id'=>$area->id,'ativo'=>true]));
        foreach(['os-0','os-2','os-3'] as $key){$id=(new Activities(new FakeTotvs()))->link($this->admin,(int)$book->id,$key);CompletedOrder::set($id,$this->admin);$this->activities[]=$id;}
        $this->mockService(\App\Integration\Totvs\GatewayInterface::class,fn()=>new FakeTotvs());
        $this->login($this->admin);$this->enableCsrfToken('PCM_ENTRESSAFRA_CSRF');PeriodoContexto::set($this->season);
    }
    protected function tearDown(): void
    {
        PeriodoContexto::set(null);Access::table('Auditorias')->deleteAll(['insumo_id IS NOT'=>null]);Access::table('Insumos')->deleteAll([]);parent::tearDown();
    }
    private function login(int $actor): void
    {
        $user=Access::actor($actor);$this->session(['Auth'=>['id'=>$actor,'stamp'=>hash('sha256',$user->senha_hash),'last'=>time()],'Periodo'=>['id'=>$this->season,'usuario_id'=>$actor]]);
    }
    private function hours(int $index=0,string $employee='pessoa-1'): int
    {
        return (new TimeEntries(new FakeTotvs()))->save($this->admin,['atividade_id'=>$this->activities[$index],'funcionario_chave'=>$employee,'inicio'=>'2026-10-21T07:00','fim'=>'2026-10-21T09:00','descricao'=>'Serviço de teste '.$index]);
    }
    private function supplies(int $index=0,int $count=1): array
    {
        $rows=array_fill(0,$count,['funcionario_chave'=>'pessoa-1','data'=>'21/10/2026','material'=>'Rolamento da O.S. '.$index,'unidade'=>'und','quantidade'=>'2,5']);
        return (new Insumos(new FakeTotvs()))->saveBatch($this->admin,['atividade_id'=>$this->activities[$index],'insumos'=>$rows]);
    }
    private function selection(array $ids,string $alias='Insumos'): array
    {
        return array_map(static fn(int $id):array=>['id'=>$id,'revisao'=>(int)Access::table($alias)->get($id)->revisao_pcm],$ids);
    }
    private function postSelection(array $ids,string $category='insumos',string $action='lancado',string $reason=''): array
    {
        $revisions=[];foreach($this->selection($ids,$category==='horas'?'Apontamentos':'Insumos') as $row)$revisions[$row['id']]=$row['revisao'];
        return ['categoria'=>$category,'selecionados'=>$ids,'revisoes'=>$revisions,'acao'=>$action,'confirmar'=>'1','motivo'=>$reason];
    }
    private function bulkPreview(int $index=0): array
    {
        $this->get('/fila-pcm?excluir_os='.$this->activities[$index].'&evolucao=concluidas&pagina=3');
        $this->assertResponseOk();
        PeriodoContexto::set($this->season);
        $this->session(['CancelamentoOs'=>$_SESSION['CancelamentoOs']]);
        return $this->viewVariable('bulkCancellation');
    }
    private function bulkPost(array $preview,string $reason='Registros incorretos'): array
    {
        return ['confirmacao'=>$preview['token'],'confirmar'=>'1','motivo'=>$reason];
    }
    public function testBulkCancellationHoursOnlySuppliesOnlyAndBoth(): void
    {
        $hours=[$this->hours(),$this->hours(2,'pessoa-2')];$supplies=[$this->supplies(1)[0],$this->supplies(2)[0]];
        $orders=Access::table('Atividades')->find()->orderBy(['id'])->all()->toArray();
        $evolution=Access::table('EvolucaoRegistros')->find()->orderBy(['id'])->all()->toArray();
        foreach ([[1,0],[0,1],[1,1]] as $index=>[$hourCount,$supplyCount]) {
            $preview=$this->bulkPreview($index);
            $this->assertSame($hourCount,$preview['preview']['apontamentos']);$this->assertSame($supplyCount,$preview['preview']['insumos']);
            $this->assertResponseContains('Justificativa da exclusão');$this->assertResponseContains('Confirmar exclusão');
            $this->post('/fila-pcm/os/'.$this->activities[$index].'/excluir-registros?evolucao=concluidas&pagina=3',$this->bulkPost($preview));
            $this->assertRedirect();$this->assertStringContainsString('pagina=3',$this->_response->getHeaderLine('Location'));
        }
        foreach ($hours as $id)$this->assertTrue(Access::table('Apontamentos')->get($id)->cancelado);
        foreach ($supplies as $id)$this->assertTrue(Access::table('Insumos')->get($id)->cancelado);
        $this->assertSame(0,(new FilaPcm())->queueCount(Access::actor($this->admin)));
        foreach ((new FilaPcm())->metrics($this->activities) as $metric){$this->assertSame(0,(int)$metric['minutos']);$this->assertSame(0,(int)$metric['pendentes']);}
        $this->assertEquals($orders,Access::table('Atividades')->find()->orderBy(['id'])->all()->toArray());
        $this->assertEquals($evolution,Access::table('EvolucaoRegistros')->find()->orderBy(['id'])->all()->toArray());
        $this->get('/fila-pcm');$this->assertResponseNotContains('Excluir registros');
    }
    public function testBulkCancellationIncludesAllPagesAndAuditsOriginalRecords(): void
    {
        $ids=[];for($i=0;$i<11;$i++)$ids[]=$this->hours(0,'pessoa-'.$i);
        $supplies=$this->supplies(0,12);$originalHours=Access::table('Apontamentos')->get($ids[0])->toArray();$originalSupply=Access::table('Insumos')->get($supplies[0])->toArray();
        $foreignHour=$this->hours(1,'pessoa-outra');$foreignSupply=$this->supplies(1)[0];
        $preview=$this->bulkPreview();$this->assertSame(11,$preview['preview']['apontamentos']);$this->assertSame(12,$preview['preview']['insumos']);
        if(getenv('FILA_CANCEL_PREVIEW'))file_put_contents(TMP.'fila-cancelamento-preview.html',(string)$this->_response->getBody());
        $this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',$this->bulkPost($preview));$this->assertRedirect();
        $this->assertSame(11,Access::table('Apontamentos')->find()->where(['atividade_id'=>$this->activities[0],'cancelado'=>true])->count());
        $this->assertSame(12,Access::table('Insumos')->find()->where(['atividade_id'=>$this->activities[0],'cancelado'=>true])->count());
        $this->assertFalse(Access::table('Apontamentos')->get($foreignHour)->cancelado);$this->assertFalse(Access::table('Insumos')->get($foreignSupply)->cancelado);
        foreach (['Apontamentos'=>[$ids[0],$originalHours,'cancelar','apontamento_id'],'Insumos'=>[$supplies[0],$originalSupply,'insumo_cancelar','insumo_id']] as $alias=>[$id,$original,$action,$key]) {
            $row=Access::table($alias)->get($id);$audit=Access::table('Auditorias')->find()->where([$key=>$id,'acao'=>$action])->firstOrFail();
            $this->assertSame($this->admin,(int)$row->alterado_por);$this->assertNotEmpty($row->modified);$this->assertSame('Registros incorretos',$audit->motivo);
            $this->assertEquals(json_decode(json_encode($original),true),json_decode($audit->antes,true));
            foreach ($original as $field=>$value)if(!in_array($field,['cancelado','alterado_por','modified','revisao_pcm'],true))$this->assertEquals($value,$row->get($field));
        }
        $batch=Access::table('Auditorias')->find()->where(['acao'=>'lote_cancelamento_os'])->firstOrFail();$after=json_decode($batch->depois,true);
        $this->assertSame($ids,$after['ids']['apontamentos']);$this->assertSame($supplies,$after['ids']['insumos']);$this->assertSame($this->season,$after['entressafra_id']);$this->assertSame('os-0',$after['os_numero']);
        $this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();$this->assertResponseContains('Cancelamento em lote da O.S.');$this->assertResponseContains('Cancelamento de insumo');$this->assertResponseContains('Registros incorretos');
        $this->assertSame(0,$this->viewVariable('hourTotal'));$this->assertSame(0,$this->viewVariable('supplyTotal'));
        $dom=new \DOMDocument();@$dom->loadHTML((string)$this->_response->getBody());$xp=new \DOMXPath($dom);$this->assertSame(0,$xp->query('//input[@name="selecionados[]"]')->length);
        $this->get('/insumos');$this->assertResponseOk();$this->assertResponseContains('Cancelado');
        $this->expectException(\DomainException::class);
        (new FilaPcm())->confirmSupplies($this->admin,$this->activities[0],$this->selection([$supplies[0]]),'lancado','',true);
    }
    public function testBulkCancellationBlocksEntireOrderWhenAnyHourOrSupplyIsConfirmed(): void
    {
        $id=$this->hours();$supplies=$this->supplies();$service=new FilaPcm();$cancel=new \App\Service\CancelamentoRegistrosOs();
        foreach (['horas','insumos'] as $category) {
            PeriodoContexto::set($this->season);
            $before=$cancel->preview($this->admin,$this->activities[0]);
            if($category==='horas')$service->confirm($this->admin,$this->activities[0],$this->selection([$id],'Apontamentos'),'lancado','',true);
            else $service->confirmSupplies($this->admin,$this->activities[0],$this->selection($supplies),'lancado','',true);
            $preview=$this->bulkPreview();$this->assertTrue($preview['preview']['bloqueado']);$this->assertResponseContains('tratamento individual');$this->assertResponseNotContains('Confirmar exclusão');
            try{$cancel->cancel($this->admin,$this->activities[0],'Erro',true,$before['assinatura']);$this->fail('TOTVS confirmado');}catch(\DomainException $e){$this->assertStringContainsString('TOTVS',$e->getMessage());}
            $this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',$this->bulkPost($preview));$this->assertRedirect();
            $this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);$this->assertFalse(Access::table('Insumos')->get($supplies[0])->cancelado);
            if($category==='horas')$service->confirm($this->admin,$this->activities[0],$this->selection([$id],'Apontamentos'),'pendente','Conferência individual',true);
        }
        $this->assertSame(0,Access::table('Auditorias')->find()->where(['acao IN'=>['cancelar','insumo_cancelar','lote_cancelamento_os']])->count());
    }
    public function testBulkCancellationRejectsNonAdminsAndMissingConfirmationOrReason(): void
    {
        $id=$this->hours();$cancel=new \App\Service\CancelamentoRegistrosOs();$signature=$cancel->preview($this->admin,$this->activities[0])['assinatura'];
        foreach([$this->pcm,$this->responsible] as $actor){
            $this->login($actor);$this->get('/fila-pcm');
            if($actor===$this->pcm){$this->assertResponseOk();$this->assertResponseNotContains('Excluir registros');}
            $this->get('/fila-pcm?excluir_os='.$this->activities[0]);$this->assertResponseCode(403);
            $this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',[]);$this->assertResponseCode(403);
            try{$cancel->cancel($actor,$this->activities[0],'Erro',true,$signature);$this->fail('Permissão indevida');}catch(\Cake\Http\Exception\ForbiddenException $e){$this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);}
        }
        $this->login($this->admin);$preview=$this->bulkPreview();
        foreach ([['motivo'=>'   '],['confirmar'=>'0'],['confirmacao'=>'invalida'],['motivo'=>['invalida']]] as $invalid) {
            $this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',array_replace($this->bulkPost($preview),$invalid));$this->assertRedirect();$this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);
        }
        $this->get('/fila-pcm/os/'.$this->activities[0].'/excluir-registros');$this->assertResponseCode(404);
        $this->_csrfToken=false;$this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',$this->bulkPost($preview));$this->assertResponseCode(403);
    }
    public function testBulkCancellationRejectsChangedPreviewAndDuplicateSubmission(): void
    {
        $this->hours();$cancel=new \App\Service\CancelamentoRegistrosOs();$preview=$this->bulkPreview();$supply=$this->supplies()[0];
        $this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',$this->bulkPost($preview));$this->assertRedirect();
        $this->assertFalse(Access::table('Insumos')->get($supply)->cancelado);
        $preview=$this->bulkPreview();$this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',$this->bulkPost($preview));$this->assertRedirect();
        $auditCount=Access::table('Auditorias')->find()->count();
        $this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',$this->bulkPost($preview));$this->assertRedirect();$this->assertSame($auditCount,Access::table('Auditorias')->find()->count());
        PeriodoContexto::set($this->season);
        try{$cancel->cancel($this->admin,$this->activities[0],'Erro',true,$preview['preview']['assinatura']);$this->fail('Lote repetido');}catch(\DomainException $e){$this->assertStringContainsString('Não há registros ativos',$e->getMessage());}
    }
    public function testBulkCancellationRollsBackAllRowsWhenBatchAuditFails(): void
    {
        $id=$this->hours();$supply=$this->supplies()[0];$cancel=new \App\Service\CancelamentoRegistrosOs();$preview=$cancel->preview($this->admin,$this->activities[0]);$audits=Access::table('Auditorias');$count=$audits->find()->count();
        $listener=static function($event,$entity){if($entity->acao==='lote_cancelamento_os')throw new \RuntimeException('Auditoria indisponível');};
        $audits->getEventManager()->on('Model.beforeSave',$listener);
        try{$cancel->cancel($this->admin,$this->activities[0],'Erro',true,$preview['assinatura']);$this->fail('Falha não propagada');}catch(\RuntimeException $e){$this->assertSame('Auditoria indisponível',$e->getMessage());}
        finally{$audits->getEventManager()->off('Model.beforeSave',$listener);}
        $this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);$this->assertFalse(Access::table('Insumos')->get($supply)->cancelado);$this->assertSame($count,$audits->find()->count());
    }
    public function testBulkCancellationIsRestrictedToSelectedOrderAndSeason(): void
    {
        $id=$this->hours();$supply=$this->supplies()[0];$preview=$this->bulkPreview();
        $this->post('/fila-pcm/os/'.$this->activities[1].'/excluir-registros',$this->bulkPost($preview));$this->assertRedirect();
        $this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);$this->assertFalse(Access::table('Insumos')->get($supply)->cancelado);
        $t=Access::table('Entressafras');$other=$t->saveOrFail($t->newEntity(['nome'=>'Outra','data_inicio'=>'2025-01-01','data_fim'=>'2025-12-31','status'=>'planejamento']));
        PeriodoContexto::set((int)$other->id);
        try{(new \App\Service\CancelamentoRegistrosOs())->preview($this->admin,$this->activities[0]);$this->fail('Outra entressafra');}catch(\Cake\Http\Exception\ForbiddenException $e){$this->assertTrue(true);}
        $this->session(['Periodo'=>['id'=>(int)$other->id,'usuario_id'=>$this->admin]]);
        $this->post('/fila-pcm/os/'.$this->activities[0].'/excluir-registros',$this->bulkPost($preview));$this->assertResponseCode(403);
        PeriodoContexto::set($this->season);
        $t->updateAll(['status'=>'encerrada'],['id'=>$this->season]);
        try{(new \App\Service\CancelamentoRegistrosOs())->cancel($this->admin,$this->activities[0],'Erro',true,$preview['preview']['assinatura']);$this->fail('Entressafra encerrada');}catch(\Cake\Http\Exception\ForbiddenException $e){$this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);}
    }
    public function testQueueIncludesHoursOnlySuppliesOnlyAndBothWithoutMultiplyingTotals(): void
    {
        $service=new FilaPcm();$actor=Access::actor($this->admin);$this->assertSame(0,$service->queueCount($actor));
        $hour=$this->hours();$only=$this->supplies(1);$this->hours(2,'pessoa-2');$this->hours(2,'pessoa-3');$both=$this->supplies(2,3);
        Access::table('Insumos')->updateAll(['created'=>'2026-09-01 00:00:00'],['id'=>$only[0]]);
        $rows=$service->queue($actor);$this->assertCount(3,$rows);$this->assertSame(3,$service->queueCount($actor));$this->assertSame($this->activities[1],(int)$rows[0]['id']);
        $byId=array_column($rows,null,'id');
        $this->assertSame(1,(int)$byId[$this->activities[0]]['apontamentos_pendentes']);$this->assertSame(0,(int)$byId[$this->activities[0]]['insumos_pendentes']);
        $this->assertSame(0,(int)$byId[$this->activities[1]]['apontamentos_pendentes']);$this->assertSame(1,(int)$byId[$this->activities[1]]['insumos_pendentes']);
        $this->assertSame(2,(int)$byId[$this->activities[2]]['apontamentos_pendentes']);$this->assertSame(3,(int)$byId[$this->activities[2]]['insumos_pendentes']);$this->assertSame(240,(int)$byId[$this->activities[2]]['minutos']);
        $service->confirm($this->pcm,$this->activities[0],$this->selection([$hour],'Apontamentos'),'lancado','',true);$this->assertSame(2,$service->queueCount($actor));
        $service->confirmSupplies($this->pcm,$this->activities[1],$this->selection($only),'lancado','',true);$this->assertSame(1,$service->queueCount($actor));
    }
    public function testQueueShowsRealEvolutionIndependentlyOfReceiptsAndTotvsStatus(): void
    {
        Access::table('EvolucaoRegistros')->deleteAll(['atividade_id'=>$this->activities[0]]);
        CompletedOrder::set($this->activities[1],$this->admin,50);
        $this->hours();$this->supplies(1);$this->hours(2,'pessoa-2');$this->supplies(2);
        Access::table('Atividades')->updateAll(['situacao_totvs'=>'F'],['id'=>$this->activities[0]]);
        $service=new FilaPcm();$actor=Access::actor($this->admin);$rows=array_column($service->queue($actor),null,'id');
        foreach([0,50,100] as $index=>$percentage)$this->assertSame((float)$percentage,$rows[$this->activities[$index]]['percentual_atual']);
        $this->assertSame(3,$service->queueCount($actor));
        $this->get('/fila-pcm');$this->assertResponseOk();$this->assertResponseContains('Evolução (%)');$this->assertResponseContains('0%');$this->assertResponseContains('50%');$this->assertResponseContains('100%');
        $this->get('/fila-pcm/os/'.$this->activities[1]);$this->assertResponseOk();$this->assertResponseContains('Percentual atual de evolução:');$this->assertResponseContains('50%');
        $db=Access::table('Atividades')->getConnection();$hours=$db->execute('SELECT * FROM apontamentos ORDER BY id')->fetchAll('assoc');$supplies=$db->execute('SELECT * FROM insumos ORDER BY id')->fetchAll('assoc');
        [$reference]=(new \App\Service\OperacaoRapida())->reference($this->season);$evolution=new \App\Service\Evolucao();$state=$evolution->state($this->activities[1],$reference);
        $evolution->saveBatch($this->admin,$this->season,$reference,[['atividade_id'=>$this->activities[1],'percentual'=>70,'revisao'=>$state['revisao']]],bin2hex(random_bytes(16)),true);
        $updated=array_column($service->queue($actor),null,'id');$this->assertSame(70.0,$updated[$this->activities[1]]['percentual_atual']);$this->assertSame(3,$service->queueCount($actor));
        $this->assertSame($hours,$db->execute('SELECT * FROM apontamentos ORDER BY id')->fetchAll('assoc'));$this->assertSame($supplies,$db->execute('SELECT * FROM insumos ORDER BY id')->fetchAll('assoc'));
        $this->get('/fila-pcm/os/'.$this->activities[2]);$this->assertResponseOk();$this->assertResponseContains('Apontamentos de horas');$this->assertResponseContains('Insumos utilizados');
    }
    public function testConfirmAndReopenAreIndependentAndKeepAuditHistory(): void
    {
        $hour=$this->hours();$supplies=$this->supplies(0,2);$service=new FilaPcm();
        $this->assertSame(2,$service->confirmSupplies($this->pcm,$this->activities[0],$this->selection($supplies),'lancado','Referência material',true));
        $this->assertSame('pendente',Access::table('Apontamentos')->get($hour)->controle_pcm);
        foreach($supplies as $id){$row=Access::table('Insumos')->get($id);$this->assertSame('lancado',$row->controle_pcm);$this->assertSame(1,(int)$row->revisao_pcm);$this->assertSame($this->pcm,(int)$row->confirmado_por);$this->assertNotNull($row->confirmado_em);}
        $this->assertSame(2,Access::table('Auditorias')->find()->where(['acao'=>'insumo_confirmacao_totvs'])->count());
        $this->assertSame(0,Access::table('Auditorias')->find()->where(['acao'=>'confirmacao_totvs'])->count());
        $service->confirmSupplies($this->pcm,$this->activities[0],$this->selection([$supplies[0]]),'pendente','Quantidade conferida novamente',true);
        $reopened=Access::table('Insumos')->get($supplies[0]);$this->assertSame('pendente',$reopened->controle_pcm);$this->assertSame(2,(int)$reopened->revisao_pcm);$this->assertNull($reopened->confirmado_em);$this->assertNull($reopened->confirmado_por);
        $service->confirm($this->admin,$this->activities[0],$this->selection([$hour],'Apontamentos'),'lancado','Horas lançadas',true);
        $queue=$service->queue(Access::actor($this->admin));$this->assertCount(1,$queue);$this->assertSame(0,(int)$queue[0]['apontamentos_pendentes']);$this->assertSame(1,(int)$queue[0]['insumos_pendentes']);
        $this->assertSame(3,Access::table('Auditorias')->find()->where(['insumo_id'=>$supplies[0]])->count());
    }
    public function testInvalidSelectionsStaleRevisionsAndForeignOrdersRollBack(): void
    {
        $supplies=$this->supplies(0,2);$foreign=$this->supplies(1);$service=new FilaPcm();
        $cases=[[$this->selection([$supplies[0],$foreign[0]]),'lancado','',true],[$this->selection([$supplies[0],$supplies[0]]),'lancado','',true],[[$this->selection([$supplies[0]])[0],['id'=>$supplies[1],'revisao'=>99]],'lancado','',true],[$this->selection($supplies),'lancado','',false],[$this->selection($supplies),'pendente','',true],[$this->selection($supplies),'cancelar','',true]];
        foreach($cases as [$selection,$action,$reason,$confirmed]){
            try{$service->confirmSupplies($this->pcm,$this->activities[0],$selection,$action,$reason,$confirmed);$this->fail('Invalid batch accepted');}catch(\DomainException){$this->assertSame(0,Access::table('Insumos')->find()->where(['controle_pcm'=>'lancado'])->count());}
        }
        $this->assertSame(0,Access::table('Auditorias')->find()->where(['acao'=>'insumo_confirmacao_totvs'])->count());
        $stale=$this->selection($supplies);$service->confirmSupplies($this->pcm,$this->activities[0],$stale,'lancado','',true);
        $this->expectException(\DomainException::class);$service->confirmSupplies($this->pcm,$this->activities[0],$stale,'lancado','',true);
    }
    public function testUnifiedHttpPageHasIndependentFormsAndAdminOnlyEditHour(): void
    {
        $supply=$this->supplies();$this->get('/fila-pcm');$this->assertResponseOk();$this->assertResponseContains('Ver registros');$this->assertResponseContains('Insumos pendentes');$this->assertResponseNotContains('Ver apontamentos');
        $this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();$this->assertResponseContains('Nenhum apontamento de horas registrado.');$this->assertResponseContains('Rolamento da O.S. 0');
        $hour=$this->hours();$this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();$this->assertResponseContains('MOENDA');$this->assertResponseContains('100%');$this->assertResponseContains('Bem de teste');$this->assertResponseContains('Editar hora');$this->assertResponseContains('Recebimento de insumo');
        $dom=new \DOMDocument();@$dom->loadHTML((string)$this->_response->getBody());$xp=new \DOMXPath($dom);
        $this->assertSame(1,$xp->query('//form[@id="horas-controle"]//input[@name="categoria" and @value="horas"]')->length);$this->assertSame(1,$xp->query('//form[@id="insumos-controle"]//input[@name="categoria" and @value="insumos"]')->length);$this->assertSame(0,$xp->query('//form//form')->length);
        if(getenv('FILA_PREVIEW'))file_put_contents(TMP.'fila-unificada-preview.html',(string)$this->_response->getBody());
        $this->login($this->pcm);$this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();$this->assertResponseNotContains('Editar hora');
        $this->post('/fila-pcm/os/'.$this->activities[0],$this->postSelection($supply));$this->assertResponseCode(302);$this->assertSame('pendente',Access::table('Apontamentos')->get($hour)->controle_pcm);$this->assertSame('lancado',Access::table('Insumos')->get($supply[0])->controle_pcm);
        $this->post('/fila-pcm/os/'.$this->activities[0],$this->postSelection($supply,'insumos','pendente','Conferência física'));$this->assertResponseCode(302);
        $this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseContains('Confirmação de insumo');$this->assertResponseContains('Reabertura de insumo');
        $this->post('/fila-pcm/os/'.$this->activities[0],['categoria'=>'outra']+$this->postSelection([$hour],'horas'));$this->assertResponseOk();$this->assertResponseContains('Categoria inválida');$this->assertSame('pendente',Access::table('Apontamentos')->get($hour)->controle_pcm);
    }
    public function testHoursOnlyPageAndIndependentPaginationKeepEveryHistoryAccessible(): void
    {
        $this->hours();$this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseContains('Nenhum insumo registrado.');
        for($i=1;$i<=10;$i++)$last=$this->hours(0,'pessoa-'.($i+1));$this->supplies(0,11);
        $this->get('/fila-pcm/os/'.$this->activities[0].'?page=2&insumos_pagina=2&historico_pagina=2');$this->assertResponseOk();
        $dom=new \DOMDocument();@$dom->loadHTML((string)$this->_response->getBody());$xp=new \DOMXPath($dom);
        $this->assertSame(1,$xp->query('//*[@id="horas"]//tbody/tr')->length);$this->assertSame(1,$xp->query('//*[@id="insumos"]//tbody/tr')->length);$this->assertSame(2,$xp->query('//*[@id="historico"]/details')->length);
        foreach($xp->query('//nav[@aria-label="Paginação de insumos"]/a') as $link){$this->assertStringContainsString('/fila-pcm/os/'.$this->activities[0],$link->getAttribute('href'));$this->assertStringContainsString('historico_pagina=2',$link->getAttribute('href'));}
        $this->cancellationApi($this->activities[0],$this->cancellationData($last),200);
        $this->get('/fila-pcm/os/'.$this->activities[0].'?page=2');$this->assertResponseOk();
        $this->assertSame(1,$this->viewVariable('hourPage'));$this->assertSame(10,$this->viewVariable('hourTotal'));
        $this->assertNotContains($last,$this->viewVariable('rows')->extract('id')->toList());
    }
    public function testPeriodsPermissionsAndClosedSeasonCannotBeBypassed(): void
    {
        $supplies=$this->supplies();$this->login($this->responsible);$this->get('/fila-pcm');$this->assertResponseCode(403);$this->post('/fila-pcm/os/'.$this->activities[0],$this->postSelection($supplies));$this->assertResponseCode(403);
        $this->login($this->admin);$t=Access::table('Entressafras');$other=$t->saveOrFail($t->newEntity(['nome'=>'Outra','data_inicio'=>'2026-09-01','data_fim'=>'2027-04-30','status'=>'planejamento']));
        $base=Access::table('Atividades')->get($this->activities[0])->toArray();unset($base['id']);$base['entressafra_id']=$other->id;$base['caderno_id']=null;$base['os_chave']='outra-os';$base['os_numero']='OUTRA';
        PeriodoContexto::set(null);$activity=Access::table('Atividades')->saveOrFail(Access::entity(Access::table('Atividades'),$base));PeriodoContexto::set($this->season);
        PeriodoContexto::set(null);$foreignData=Access::table('Insumos')->get($supplies[0])->toArray();unset($foreignData['id']);$foreignData['atividade_id']=$activity->id;$foreignData['material']='Material de outra entressafra';
        $foreign=Access::table('Insumos')->saveOrFail(Access::entity(Access::table('Insumos'),$foreignData));PeriodoContexto::set($this->season);
        $this->assertSame(1,(new FilaPcm())->queueCount(Access::actor($this->admin)));$this->assertCount(1,(new FilaPcm())->queue(Access::actor($this->admin)));
        $this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();$this->assertResponseNotContains('Material de outra entressafra');
        $this->post('/fila-pcm/os/'.$this->activities[0],$this->postSelection([(int)$foreign->id]));$this->assertResponseOk();$this->assertSame('pendente',Access::table('Insumos')->get($foreign->id)->controle_pcm);
        $this->get('/fila-pcm/os/'.$activity->id);$this->assertResponseCode(403);
        $this->post('/fila-pcm/os/'.$activity->id,$this->postSelection($supplies));$this->assertResponseCode(403);
        $t->updateAll(['status'=>'encerrada'],['id'=>$this->season]);$this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();
        $this->post('/fila-pcm/os/'.$this->activities[0],$this->postSelection($supplies));$this->assertResponseCode(403);$this->assertSame('pendente',Access::table('Insumos')->get($supplies[0])->controle_pcm);
    }
    private function filterScenario(): array
    {
        Access::table('EvolucaoRegistros')->deleteAll(['atividade_id'=>$this->activities[0]]);
        CompletedOrder::set($this->activities[1],$this->admin,50);
        $this->hours();$this->supplies(1);$this->hours(2,'pessoa-2');$this->supplies(2,2);
        $activity=Access::table('Atividades')->get($this->activities[0]);
        $book=Access::table('Cadernos')->get($activity->caderno_id);
        $areas=Access::table('AreasFabrica');
        $area=$areas->saveOrFail(Access::entity($areas,['nome'=>'CALDEIRARIA','entressafra_id'=>$this->season]));
        $books=Access::table('Cadernos');
        $other=$books->saveOrFail($books->newEntity(['nome'=>'Caderno Caldeiraria','entressafra_id'=>$this->season,'setor_id'=>$book->setor_id,'area_curva_id'=>$area->id,'ativo'=>true]));
        Access::table('Atividades')->updateAll(['caderno_id'=>$other->id],['id'=>$this->activities[2]]);
        // Evolution, not the TOTVS closed flag, defines completion.
        Access::table('Atividades')->updateAll(['situacao_totvs'=>'F'],['id'=>$this->activities[0]]);
        Access::table('Atividades')->updateAll(['situacao_totvs'=>'L'],['id'=>$this->activities[2]]);
        return ['moenda'=>(string)$book->area_curva_id,'caldeiraria'=>(string)$area->id];
    }
    public function testQueueFiltersSectorEvolutionAndCombinationsWithoutWriting(): void
    {
        $sectors=$this->filterScenario();$service=new FilaPcm();$actor=Access::actor($this->admin);
        $db=Access::table('Atividades')->getConnection();$before=[];
        foreach(['atividades','apontamentos','insumos','evolucao_registros','auditorias'] as $table) {
            $before[$table]=$db->execute('SELECT * FROM '.$table.' ORDER BY id')->fetchAll('assoc');
        }
        foreach(['zero'=>0,'andamento'=>1,'concluidas'=>2] as $filter=>$index) {
            $rows=$service->queue($actor,null,['evolucao'=>$filter]);
            $this->assertSame([$this->activities[$index]],array_map('intval',array_column($rows,'id')));
            $this->assertSame(1,$service->queueCount($actor,['evolucao'=>$filter]));
        }
        $this->assertCount(2,$service->queue($actor,null,['setor'=>$sectors['moenda']]));
        $this->assertCount(1,$service->queue($actor,null,['setor'=>$sectors['caldeiraria']]));
        $this->assertSame([],$service->queue($actor,null,['setor'=>$sectors['moenda'],'evolucao'=>'concluidas']));
        $rows=$service->queue($actor,null,['setor'=>$sectors['caldeiraria'],'evolucao'=>'concluidas']);
        $this->assertSame(1,(int)$rows[0]['apontamentos_pendentes']);$this->assertSame(2,(int)$rows[0]['insumos_pendentes']);$this->assertSame(120,(int)$rows[0]['minutos']);
        $this->assertSame(100.0,$rows[0]['percentual_atual']);
        $this->get('/fila-pcm?setor='.$sectors['caldeiraria'].'&evolucao=concluidas');$this->assertResponseOk();
        $this->assertResponseContains('Ver registros');$this->assertResponseContains('100%');
        $this->assertResponseContains('/fila-pcm/os/'.$this->activities[2]);
        $this->get('/fila-pcm/os/'.$this->activities[2]);$this->assertResponseOk();$this->assertResponseContains('Apontamentos de horas');$this->assertResponseContains('Insumos utilizados');
        foreach($before as $table=>$rows) { $this->assertSame($rows,$db->execute('SELECT * FROM '.$table.' ORDER BY id')->fetchAll('assoc')); }
    }
    public function testQueueFilterFormClearInvalidInputAndSeasonIsolation(): void
    {
        $sectors=$this->filterScenario();
        $areas=Access::table('AreasFabrica');$foreign=$areas->saveOrFail(Access::entity($areas,['nome'=>'FORA DO PERÍODO','entressafra_id'=>null]));
        $this->get('/fila-pcm?setor='.$sectors['moenda'].'&evolucao=andamento');$this->assertResponseOk();
        $this->assertResponseNotContains('FORA DO PERÍODO');
        $dom=new \DOMDocument();@$dom->loadHTML((string)$this->_response->getBody());$xp=new \DOMXPath($dom);
        $this->assertSame(1,$xp->query('//form[@id="fila-filtros" and @method="get"]')->length);
        $this->assertSame(1,$xp->query('//select[@name="setor"]/option[@selected and @value="'.$sectors['moenda'].'"]')->length);
        $this->assertSame(1,$xp->query('//select[@name="evolucao"]/option[@selected and @value="andamento"]')->length);
        $this->assertSame('/fila-pcm',$xp->query('//a[text()="Limpar filtros"]')->item(0)->getAttribute('href'));
        $this->assertSame(1,$xp->query('//table/tbody/tr')->length);
        $this->get('/fila-pcm');$this->assertResponseOk();
        $dom=new \DOMDocument();@$dom->loadHTML((string)$this->_response->getBody());$xp=new \DOMXPath($dom);
        $this->assertSame(3,$xp->query('//table/tbody/tr')->length);
        foreach(['setor='.$foreign->id,'setor=1%20OR%201=1','setor[]=1','evolucao[]=zero','evolucao=invalida'] as $query) {
            $this->get('/fila-pcm?'.$query);$this->assertResponseCode(400);
        }
        $this->login($this->pcm);$this->get('/fila-pcm?evolucao=concluidas');$this->assertResponseOk();
        $this->login($this->responsible);$this->get('/fila-pcm?evolucao=concluidas');$this->assertResponseCode(403);
    }
    public function testQueueFiltersBeforePaginationAndPreservesQuery(): void
    {
        $sectors=$this->filterScenario();$activityTable=Access::table('Atividades');$supplyTable=Access::table('Insumos');
        $base=$activityTable->get($this->activities[0])->toArray();unset($base['id']);
        $supply=$supplyTable->find()->where(['atividade_id'=>$this->activities[1]])->firstOrFail()->toArray();unset($supply['id']);
        $ids=[];
        for($i=0;$i<11;$i++) {
            $data=array_replace($base,['os_chave'=>'filtro-'.$i,'os_numero'=>'FILTRO-'.str_pad((string)$i,2,'0',STR_PAD_LEFT)]);
            $id=(int)$activityTable->saveOrFail(Access::entity($activityTable,$data))->id;$ids[]=$id;
            CompletedOrder::set($id,$this->admin);
            $supplyTable->saveOrFail(Access::entity($supplyTable,array_replace($supply,['atividade_id'=>$id])));
        }
        $filters=['setor'=>$sectors['moenda'],'evolucao'=>'concluidas'];$service=new FilaPcm();$actor=Access::actor($this->admin);
        $first=$service->queuePage($actor,1,$filters);$last=$service->queuePage($actor,2,$filters);
        $this->assertSame(11,$first['total']);$this->assertSame(2,$first['pages']);$this->assertCount(10,$first['rows']);$this->assertCount(1,$last['rows']);
        $this->assertSame($ids,array_map('intval',array_column(array_merge($first['rows'],$last['rows']),'id')));
        $this->assertSame(2,$service->queuePage($actor,999,$filters)['page']);
        $this->get('/fila-pcm?'.http_build_query($filters));$this->assertResponseOk();
        $dom=new \DOMDocument();@$dom->loadHTML((string)$this->_response->getBody());$xp=new \DOMXPath($dom);
        $next=$xp->query('//nav[@aria-label="Paginação"]/a[text()="Próxima"]')->item(0)->getAttribute('href');
        parse_str((string)parse_url($next,PHP_URL_QUERY),$query);
        foreach (['pagina'=>'2']+$filters as $key=>$value) { $this->assertSame($value,$query[$key]); }
        $this->assertSame((string)$this->season,$query['entressafra_id']);
        $this->get($next);$this->assertResponseOk();$this->assertResponseContains('Página 2 de 2');$this->assertResponseContains('FILTRO-10');$this->assertResponseNotContains('FILTRO-00');
        if(getenv('FILA_FILTER_PREVIEW'))file_put_contents(TMP.'fila-filtros-preview.html',(string)$this->_response->getBody());
    }
    public function testQueueZeroFilterIncludesMissingAndExplicitZeroAndFollowsEvolutionChanges(): void
    {
        $this->filterScenario();$service=new FilaPcm();$actor=Access::actor($this->admin);
        CompletedOrder::set($this->activities[1],$this->admin,0);
        $this->assertSame(2,$service->queueCount($actor,['evolucao'=>'zero']));
        foreach([1,99] as $percentage) {
            CompletedOrder::set($this->activities[1],$this->admin,$percentage);
            $rows=$service->queue($actor,null,['evolucao'=>'andamento']);
            $this->assertSame([$this->activities[1]],array_map('intval',array_column($rows,'id')));
            $this->assertSame((float)$percentage,$rows[0]['percentual_atual']);
        }
        [$reference]=(new \App\Service\OperacaoRapida())->reference($this->season);
        $evolution=new \App\Service\Evolucao();$state=$evolution->state($this->activities[1],$reference);
        $evolution->saveBatch($this->admin,$this->season,$reference,[['atividade_id'=>$this->activities[1],'percentual'=>100,'revisao'=>$state['revisao']]],bin2hex(random_bytes(16)),true);
        $this->assertSame(2,$service->queueCount($actor,['evolucao'=>'concluidas']));
        $this->assertSame(0,$service->queueCount($actor,['evolucao'=>'andamento']));
    }
    public function testQueueSectorFallbackForOrderWithoutNotebook(): void
    {
        $this->supplies();$activity=Access::table('Atividades')->get($this->activities[0]);
        Access::table('Atividades')->updateAll(['caderno_id'=>null],['id'=>$activity->id]);
        $service=new FilaPcm();$actor=Access::actor($this->admin);$key='equipe_'.$activity->setor_executante_id;
        $this->assertArrayHasKey($key,$service->sectorOptions($actor));
        $rows=$service->queue($actor,null,['setor'=>$key,'evolucao'=>'concluidas']);
        $this->assertCount(1,$rows);$this->assertSame((int)$activity->id,(int)$rows[0]['id']);
        $this->get('/fila-pcm?setor='.$key.'&evolucao=concluidas');$this->assertResponseOk();$this->assertResponseContains('Ver registros');
    }
    private function descriptionScenario(): array
    {
        $sectors=$this->filterScenario();
        foreach (['005316','005525','005897'] as $i=>$number) {
            Access::table('Atividades')->updateAll(['os_numero'=>$number,'os_filial'=>'01','os_chave'=>\App\Integration\Totvs\Orders::key('01',$number)],['id'=>$this->activities[$i]]);
        }
        return $sectors;
    }
    private function descriptionRow(string $number,string $description,string $branch='01'): array
    {
        return ['numero'=>$number,'filial'=>$branch,'codigo_servico'=>'1','codigo_area'=>'A0','centro_custo'=>'CC','data_origem'=>'20260101','situacao'=>'C','termino'=>'S','bem'=>'BEM DO TOTVS','servico'=>'ENTRESSAFRA','correspondencias_servico'=>1,'identidades'=>1,'descricao_totvs'=>$description];
    }
    public function testLiveDescriptionsAreBatchedForHoursSuppliesBothAndFilteredQueue(): void
    {
        $sectors=$this->descriptionScenario();$calls=new \ArrayObject();
        $descriptions=['005316'=>'MANUTENÇÃO CORRETIVA ILUMINAÇÃO','005525'=>'DESMONTAGEM E MONTAGEM CORRENTE E TALISCAS DA ESTEIRA METALICA','005897'=>'DESMONTAGEM 4 T'];
        $this->mockService(\App\Integration\Totvs\ListOrders::class,fn()=>new \App\Integration\Totvs\ListOrders(function($sql,$params)use(&$calls,$descriptions){
            $calls[]=$params;$out=[];
            foreach($descriptions as $number=>$description) { if(in_array($number,$params,true))$out[]=$this->descriptionRow($number,$description); }
            return $out;
        }));
        $db=Access::table('Atividades')->getConnection();$before=[];
        foreach(['atividades','apontamentos','insumos','evolucao_registros','auditorias'] as $table)$before[$table]=$db->execute('SELECT * FROM '.$table.' ORDER BY id')->fetchAll('assoc');
        $this->get('/fila-pcm');$this->assertResponseOk();$this->assertCount(1,$calls);
        foreach($descriptions as $number=>$description) { $this->assertResponseContains($number);$this->assertResponseContains($description); }
        $this->assertResponseNotContains('Descrição não informada');$this->assertResponseContains('Bem de teste');
        $this->assertSame('01',$calls[0]['filial']);$this->assertSame(['005316','005525','005897'],[$calls[0]['n0'],$calls[0]['n1'],$calls[0]['n2']]);
        foreach($this->activities as $i=>$id) {
            $this->get('/fila-pcm/os/'.$id);$this->assertResponseOk();$this->assertResponseContains(array_values($descriptions)[$i]);
        }
        $this->get('/fila-pcm?setor='.$sectors['caldeiraria'].'&evolucao=concluidas');$this->assertResponseOk();
        $this->assertResponseContains('DESMONTAGEM 4 T');$this->assertResponseNotContains('MANUTENÇÃO CORRETIVA ILUMINAÇÃO');
        $this->assertSame('005897',$calls[count($calls)-1]['n0']);$this->assertSame('',$calls[count($calls)-1]['n1']);
        foreach($before as $table=>$rows)$this->assertSame($rows,$db->execute('SELECT * FROM '.$table.' ORDER BY id')->fetchAll('assoc'));
    }
    public function testLocalDescriptionKeepsPriorityAndDoesNotRequireTotvsLookup(): void
    {
        $this->descriptionScenario();
        (new \App\Service\DescricaoAtividade())->save($this->admin,$this->activities[0],'Complemento local conferido','PCM');
        $calls=new \ArrayObject();
        $this->mockService(\App\Integration\Totvs\ListOrders::class,fn()=>new \App\Integration\Totvs\ListOrders(function($sql,$params)use(&$calls){$calls[]=$params;return [];}));
        $this->get('/fila-pcm');$this->assertResponseOk();$this->assertResponseContains('Complemento local conferido');
        $this->assertNotContains('005316',$calls[0]);
        $this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();$this->assertResponseContains('Complemento local conferido');$this->assertCount(1,$calls);
        $this->assertSame('Complemento local conferido',Access::table('Atividades')->get($this->activities[0])->descricao_atividade);
    }
    public function testMissingAmbiguousOrUnavailableTotvsKeepsQueueAndDetailAccessible(): void
    {
        $this->descriptionScenario();$table=Access::table('Atividades');
        $snapshot=json_decode($table->get($this->activities[0])->snapshot_totvs,true);$snapshot['descricao_totvs']='Descrição histórica preservada';
        $table->updateAll(['snapshot_totvs'=>json_encode($snapshot,JSON_THROW_ON_ERROR)],['id'=>$this->activities[0]]);
        foreach(['missing','unavailable','ambiguous','blank','wrong_branch'] as $mode) {
            $this->mockService(\App\Integration\Totvs\ListOrders::class,fn()=>new \App\Integration\Totvs\ListOrders(function()use($mode){
                if($mode==='unavailable')throw new \RuntimeException('Credenciais privadas não devem aparecer');
                if($mode==='missing')return [];
                $row=$this->descriptionRow('005316',$mode==='blank'?'':'Descrição que não pode substituir o histórico',$mode==='wrong_branch'?'02':'01');
                return $mode==='ambiguous'?[$row,$row]:[$row];
            }));
            $this->get('/fila-pcm');$this->assertResponseOk();$this->assertResponseContains('Descrição histórica preservada');$this->assertResponseContains('Ver registros');
            $this->assertResponseNotContains('Credenciais privadas');$this->assertResponseNotContains('Descrição que não pode substituir');
            $this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();$this->assertResponseContains('Descrição histórica preservada');
        }
    }
    public function testOrderNumberFilterPreservesZerosOverridesSectorAndKeepsEvolution(): void
    {
        $this->hours();$this->supplies(1);$this->hours(2,'pessoa-2');$this->supplies(2);
        $t=Access::table('Atividades');
        foreach(['006099','006100','006101'] as $i=>$number)$t->updateAll(['os_numero'=>$number],['id'=>$this->activities[$i]]);
        $sector=array_key_first((new FilaPcm())->sectorOptions(Access::actor($this->admin)));
        foreach(['006099','006100','006101'] as $i=>$number){
            $this->get('/fila-pcm?os_numero='.$number);$this->assertResponseOk();$this->assertCount(1,$this->viewVariable('rows'));$this->assertSame($number,$this->viewVariable('rows')[0]['os_numero']);
        }
        $actor=Access::actor($this->admin);$service=new FilaPcm();
        $this->assertCount(1,$service->queue($actor,null,['os_numero'=>'006099','setor'=>'equipe_999999','evolucao'=>'concluidas']));
        $this->assertCount(0,$service->queue($actor,null,['os_numero'=>'006099','evolucao'=>'andamento']));
        $this->get('/fila-pcm?os_numero=006099&setor='.$sector.'&evolucao=concluidas');$this->assertResponseOk();$this->assertResponseContains('value="006099"');
        foreach(['os_numero[]=1','os_numero=1%27','os_numero=abc'] as $query){$this->get('/fila-pcm?'.$query);$this->assertResponseCode(400);}
    }
    public function testIndividualCancellationAuditsOriginalAndPreservesOtherEntriesAndSupplies(): void
    {
        $id=$this->hours();$other=$this->hours(0,'pessoa-2');$supplies=$this->supplies();
        $t=Access::table('Apontamentos');$before=$t->get($id)->toArray();$otherBefore=$t->get($other)->toArray();$supplyBefore=Access::table('Insumos')->get($supplies[0])->toArray();
        $this->get('/fila-pcm/os/'.$this->activities[0].'?cancelar='.$id);$this->assertResponseOk();$this->assertResponseContains('Motivo da exclusão');$this->assertResponseContains('Serviço de teste 0');
        $data=['acao'=>'cancelar','apontamento_id'=>(string)$id,'revisao'=>(string)$before['revisao_pcm'],'confirmar'=>'1','motivo'=>'Registro incorreto'];
        $this->post('/fila-pcm/os/'.$this->activities[0],$data);$this->assertRedirect();
        $row=$t->get($id);$this->assertTrue($row->cancelado);$this->assertSame($this->admin,(int)$row->alterado_por);
        foreach(['descricao','minutos','inicio','fim','snapshot','funcionario_chave','atividade_id'] as $field)$this->assertEquals($before[$field],$row->get($field));
        $audit=Access::table('Auditorias')->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->firstOrFail();
        $this->assertSame('Registro incorreto',$audit->motivo);$this->assertSame($this->admin,(int)$audit->usuario_id);$this->assertNotEmpty($audit->created);$this->assertFalse(json_decode($audit->antes,true)['cancelado']);$this->assertTrue(json_decode($audit->depois,true)['cancelado']);
        $this->assertEquals($otherBefore,$t->get($other)->toArray());$this->assertEquals($supplyBefore,Access::table('Insumos')->get($supplies[0])->toArray());
        $queue=(new FilaPcm())->queue(Access::actor($this->admin));$this->assertSame(120,(int)$queue[0]['minutos']);$this->assertSame(1,(int)$queue[0]['apontamentos_pendentes']);$this->assertSame(1,(int)$queue[0]['insumos_pendentes']);
        $this->post('/fila-pcm/os/'.$this->activities[0],$data);$this->assertResponseOk();$this->assertSame(1,Access::table('Auditorias')->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->count());
        (new TimeEntries(new FakeTotvs()))->change($this->admin,$other,'cancelar','Outro registro incorreto',$this->activities[0]);
        $this->assertSame(0,(int)(new FilaPcm())->metrics([$this->activities[0]])[$this->activities[0]]['minutos']);
        (new FilaPcm())->confirmSupplies($this->admin,$this->activities[0],$this->selection($supplies),'lancado','',true);$this->assertSame(0,(new FilaPcm())->queueCount(Access::actor($this->admin)));
    }
    public function testCancellationRejectsRolesMissingReasonForeignOrderStaleRevisionAndTotvs(): void
    {
        $id=$this->hours();$service=new TimeEntries(new FakeTotvs());
        foreach([$this->pcm,$this->responsible] as $actor){
            try{$service->change($actor,$id,'cancelar','Erro');$this->fail('Permissão indevida');}catch(\Cake\Http\Exception\ForbiddenException $e){$this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);}
            $this->login($actor);$this->post('/fila-pcm/os/'.$this->activities[0],['acao'=>'cancelar']);$this->assertResponseCode(403);
        }
        $this->login($this->admin);
        foreach([['',$this->activities[0],0],['Erro',$this->activities[1],0],['Erro',$this->activities[0],99]] as [$reason,$activity,$revision]){
            try{$service->change($this->admin,$id,'cancelar',$reason,$activity,$revision);$this->fail('Cancelamento indevido');}catch(\DomainException $e){$this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);}
        }
        (new FilaPcm())->confirm($this->admin,$this->activities[0],$this->selection([$id],'Apontamentos'),'lancado','',true);
        try{$service->change($this->admin,$id,'cancelar','Erro',$this->activities[0]);$this->fail('TOTVS confirmado');}catch(\DomainException $e){$this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);}
        $this->assertSame(0,Access::table('Auditorias')->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->count());
    }

    public function testConfirmedCancellationRequiresAcknowledgementAndPreservesConfirmation(): void
    {
        $id=$this->hours();$other=$this->hours(0,'pessoa-2');$supplies=$this->supplies();
        (new FilaPcm())->confirm($this->admin,$this->activities[0],$this->selection([$id],'Apontamentos'),'lancado','',true);
        $table=Access::table('Apontamentos');$before=$table->get($id)->toArray();
        $otherBefore=$table->get($other)->toArray();$supplyBefore=Access::table('Insumos')->get($supplies[0])->toArray();
        $data=['acao'=>'cancelar','apontamento_id'=>(string)$id,'revisao'=>(string)$before['revisao_pcm'],'confirmar'=>'1','motivo'=>'Exclusão conferida'];
        $url='/fila-pcm/os/'.$this->activities[0];
        $this->get($url);$this->assertResponseOk();$this->assertResponseContains('data-cancel-entry="'.$id.'"');
        $this->assertEquals($before,$table->get($id)->toArray());
        $this->replaceRequest(['headers'=>['X-Requested-With'=>'XMLHttpRequest']]);$this->post($url,$data);$this->assertResponseCode(422);$this->assertFalse($table->get($id)->cancelado);
        $data['ciencia_totvs']='1';
        $this->replaceRequest(['headers'=>['X-Requested-With'=>'XMLHttpRequest']]);$this->post($url,array_replace($data,['motivo'=>'   ']));$this->assertResponseCode(422);$this->assertFalse($table->get($id)->cancelado);
        $this->replaceRequest(['headers'=>['X-Requested-With'=>'XMLHttpRequest']]);$this->post($url,$data);$this->assertResponseOk();$this->assertResponseContains('"success":true');
        $row=$table->get($id);$this->assertTrue($row->cancelado);
        foreach(['controle_pcm','confirmado_por','confirmado_em','snapshot','minutos','inicio','fim','descricao'] as $field)$this->assertEquals($before[$field],$row->get($field));
        $this->assertEquals($otherBefore,$table->get($other)->toArray());$this->assertEquals($supplyBefore,Access::table('Insumos')->get($supplies[0])->toArray());
        $audits=Access::table('Auditorias');$this->assertSame(1,$audits->find()->where(['apontamento_id'=>$id,'acao'=>'confirmacao_totvs'])->count());
        $audit=$audits->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->firstOrFail();
        $this->assertTrue(json_decode($audit->depois,true)['ciencia_totvs']);
        $this->replaceRequest(['headers'=>['X-Requested-With'=>'XMLHttpRequest']]);$this->post($url,$data);$this->assertResponseCode(422);$this->assertSame(1,$audits->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->count());
        $this->get($url);$this->assertResponseOk();$this->assertResponseNotContains('data-cancel-entry="'.$id.'"');
    }
    public function testReproduceLegacyCancellationHtmlResponses(): void
    {
        $id=$this->hours();$url='/fila-pcm/os/'.$this->activities[0];
        $data=['acao'=>'cancelar','apontamento_id'=>(string)$id,'revisao'=>'0','confirmar'=>'1','motivo'=>'Test'];
        $this->replaceRequest(['headers'=>['X-Requested-With'=>'XMLHttpRequest']]);
        $this->post($url,$data+['_csrfToken'=>'invalid']);$this->assertResponseCode(403);
        $this->assertStringContainsString('text/html',$this->_response->getHeaderLine('Content-Type'));
        $this->login($this->pcm);$this->replaceRequest(['headers'=>['X-Requested-With'=>'XMLHttpRequest']]);
        $this->post($url,$data);$this->assertResponseCode(403);
        $this->assertStringContainsString('text/html',$this->_response->getHeaderLine('Content-Type'));
        $this->session(['Auth'=>['id'=>0]]);$this->replaceRequest(['headers'=>['X-Requested-With'=>'XMLHttpRequest']]);
        $this->post($url,$data);$this->assertRedirect(['controller'=>'Auth','action'=>'login']);
        $this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);
    }

    private function cancellationData(int $id): array
    {
        return ['apontamento_id'=>(string)$id,'revisao'=>(string)Access::table('Apontamentos')->get($id)->revisao_pcm,
            'confirmar'=>'1','motivo'=>'Cancelamento de teste isolado'];
    }
    private function cancellationApi(int $activity,array $data,int $status): array
    {
        // JSON is guaranteed even without the AJAX header.
        $this->replaceRequest([]);
        $this->post('/fila-pcm/os/'.$activity.'/excluir-apontamento',$data);
        $this->assertResponseCode($status,(string)$this->_response->getBody());
        $this->assertStringContainsString('application/json',$this->_response->getHeaderLine('Content-Type'));
        $this->assertFalse($this->_response->hasHeader('Location'));
        return json_decode((string)$this->_response->getBody(),true,512,JSON_THROW_ON_ERROR);
    }
    public function testCancellationApiPendingConfirmedPersistenceAndDuplicate(): void
    {
        $table=Access::table('Apontamentos');$other=$this->hours(0,'pessoa-2');$supply=$this->supplies()[0];
        $otherBefore=$table->get($other)->toArray();$supplyBefore=Access::table('Insumos')->get($supply)->toArray();
        foreach ([false,true] as $confirmed) {
            $id=$this->hours();
            if ($confirmed) {(new FilaPcm())->confirm($this->admin,$this->activities[0],$this->selection([$id],'Apontamentos'),'lancado','',true);}
            $before=$table->get($id)->toArray();$data=$this->cancellationData($id);
            if ($confirmed) {$data['ciencia_totvs']='1';}
            $result=$this->cancellationApi($this->activities[0],$data,200);
            $this->assertSame(['success'=>true,'apontamento_id'=>$id,'cancelado'=>true],$result);
            $row=$table->get($id);$this->assertTrue($row->cancelado);
            foreach (['controle_pcm','confirmado_por','confirmado_em','snapshot','minutos','inicio','fim','descricao'] as $field) {$this->assertEquals($before[$field],$row->get($field));}
            $audit=Access::table('Auditorias')->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->firstOrFail();
            $this->assertSame($data['motivo'],$audit->motivo);$this->assertSame($this->admin,(int)$audit->usuario_id);
            $this->assertTrue(json_decode($audit->depois,true)['cancelado']);
            $this->assertFalse($this->cancellationApi($this->activities[0],$data,409)['success']);
            $this->assertSame(1,Access::table('Auditorias')->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->count());
        }
        $this->assertEquals($otherBefore,$table->get($other)->toArray());
        $this->assertEquals($supplyBefore,Access::table('Insumos')->get($supply)->toArray());
        $this->get('/fila-pcm/os/'.$this->activities[0]);$this->assertResponseOk();
        $this->assertResponseContains('/fila-pcm/os/'.$this->activities[0].'/excluir-apontamento');
        $this->assertSame([$other],$this->viewVariable('rows')->extract('id')->toList());
        $this->assertSame(1,$this->viewVariable('hourTotal'));
        $this->assertResponseContains('Todas as atividades da O.S.');
        $this->assertResponseContains('Cancelamento de teste isolado');
    }
    public function testCancellationApiValidationAndNotFound(): void
    {
        $id=$this->hours();$data=$this->cancellationData($id);
        foreach (['','   '] as $reason) {$this->assertFalse($this->cancellationApi($this->activities[0],array_replace($data,['motivo'=>$reason]),422)['success']);}
        $this->cancellationApi($this->activities[1],$data,404);
        $this->cancellationApi(99999999,$data,404);
        $this->cancellationApi($this->activities[0],array_replace($data,['apontamento_id'=>'99999999']),404);
        $this->cancellationApi($this->activities[0],array_replace($data,['revisao'=>'99']),409);
        (new FilaPcm())->confirm($this->admin,$this->activities[0],$this->selection([$id],'Apontamentos'),'lancado','',true);
        $data=$this->cancellationData($id);
        $this->cancellationApi($this->activities[0],$data,422);
        $this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);
    }
    public function testCancellationApiCsrfPermissionAndExpiredSession(): void
    {
        $id=$this->hours();$data=$this->cancellationData($id);
        $result=$this->cancellationApi($this->activities[0],$data+['_csrfToken'=>'invalid'],403);
        $this->assertSame('csrf_invalido',$result['code']);
        foreach ([$this->pcm,$this->responsible] as $actor) {
            $this->login($actor);$this->assertFalse($this->cancellationApi($this->activities[0],$data,403)['success']);
        }
        $this->login($this->admin);$this->session(['Auth'=>['last'=>time()-1801]]);
        $this->assertSame('sessao_expirada',$this->cancellationApi($this->activities[0],$data,401)['code']);
        $this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);
        $this->assertSame(0,Access::table('Auditorias')->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->count());
    }
    public function testCancellationApiPostOnlyAndInvalidRoute(): void
    {
        $id=$this->hours();$url='/fila-pcm/os/'.$this->activities[0].'/excluir-apontamento';
        $this->get($url);$this->assertResponseCode(405);$this->assertHeader('Allow','POST');
        $this->assertStringContainsString('application/json',$this->_response->getHeaderLine('Content-Type'));
        $this->assertFalse(json_decode((string)$this->_response->getBody(),true,512,JSON_THROW_ON_ERROR)['success']);
        $this->post('/fila-pcm/os/invalid/excluir-apontamento',$this->cancellationData($id));$this->assertResponseCode(404);
        $this->assertStringContainsString('application/json',$this->_response->getHeaderLine('Content-Type'));
        $this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);
    }
    public function testCancellationApiDatabaseErrorRollsBack(): void
    {
        $id=$this->hours();$table=Access::table('Apontamentos');$before=$table->get($id)->toArray();
        $audits=Access::table('Auditorias');
        $listener=static function($event,$row):void {
            if ($row->acao==='cancelar') {Access::table('Auditorias')->getConnection()->execute('SELECT * FROM cancellation_test_missing_table');}
        };
        \Cake\Event\EventManager::instance()->on('Model.beforeSave',$listener);
        try {
            $result=$this->cancellationApi($this->activities[0],$this->cancellationData($id),500);
            $this->assertFalse($result['success']);$this->assertSame('erro_interno',$result['code']);
            $this->assertStringNotContainsString('SELECT',$result['error']);
        } finally {\Cake\Event\EventManager::instance()->off('Model.beforeSave',$listener);}
        $this->assertEquals($before,$table->get($id)->toArray());
        $this->assertSame(0,$audits->find()->where(['apontamento_id'=>$id,'acao'=>'cancelar'])->count());
    }
    public function testCancellationApiPostgresTriggerProtectionAndMigration(): void
    {
        $db=Access::table('Apontamentos')->getConnection();
        if (!$db->getDriver() instanceof \Cake\Database\Driver\Postgres) {$this->markTestSkipped('Verificado no schema PostgreSQL descartável.');}
        $id=$this->hours();
        (new FilaPcm())->confirm($this->admin,$this->activities[0],$this->selection([$id],'Apontamentos'),'lancado','',true);
        $before=Access::table('Apontamentos')->get($id)->toArray();
        foreach ([
            ['UPDATE apontamentos SET descricao=? WHERE id=?',['Changed',$id]],
            ['UPDATE apontamentos SET cancelado=true,alterado_por=?,revisao_pcm=revisao_pcm+1 WHERE id=?',[$this->pcm,$id]],
            ['UPDATE apontamentos SET cancelado=true,confirmado_em=NULL,alterado_por=?,revisao_pcm=revisao_pcm+1 WHERE id=?',[$this->admin,$id]],
        ] as [$sql,$params]) {
            try {$db->transactional(fn()=>$db->execute($sql,$params));$this->fail('O gatilho deve preservar o apontamento confirmado.');}
            catch (\Cake\Database\Exception\QueryException $e) {$this->assertStringContainsString('P0001',$e->getMessage());}
            $this->assertEquals($before,Access::table('Apontamentos')->get($id)->toArray());
        }
        require_once ROOT.'/config/Migrations/20261112130000_AllowConfirmedEntryCancellation.php';
        $migration=new \AllowConfirmedEntryCancellation(20261112130000);
        $migration->setAdapter(new \Migrations\Db\Adapter\PostgresAdapter(['adapter'=>'pgsql','connection'=>$db]));
        $data=$this->cancellationData($id)+['ciencia_totvs'=>'1'];
        try {
            $migration->down();
            // Reproduce the actual original trigger failure through the HTTP endpoint.
            $this->cancellationApi($this->activities[0],$data,500);
            $this->assertFalse(Access::table('Apontamentos')->get($id)->cancelado);
        } finally {$migration->up();}
        $this->cancellationApi($this->activities[0],$data,200);
        $this->assertTrue(Access::table('Apontamentos')->get($id)->cancelado);
        $this->assertSame(1,Access::table('Auditorias')->find()->where(['apontamento_id'=>$id,'acao'=>'confirmacao_totvs'])->count());
    }

}
