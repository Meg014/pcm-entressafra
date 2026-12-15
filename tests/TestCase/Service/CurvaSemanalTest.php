<?php
declare(strict_types=1);
namespace App\Test\TestCase\Service;

use App\Service\{Access,CurvaSemanal,PeriodoContexto};
use Cake\TestSuite\{TestCase,IntegrationTestTrait};

class CurvaSemanalTest extends TestCase
{
    use IntegrationTestTrait;
    private int $admin;private int $pcm;private int $season;private int $area;private int $other;private int $book;private array $orders=[];private int $week;
    protected function setUp(): void
    {
        parent::setUp();PeriodoContexto::set(null);
        Access::table('Atividades')->getConnection()->execute('DELETE FROM mecanica_curva_versoes');
        foreach(['Auditorias','Insumos','EvolucaoPesos','EvolucaoMetas','EvolucaoRegistros','EvolucaoLotes','EvolucaoVersoes','CalendariosOperacionais','EvolucaoSemanas','VinculosItens','VinculosLotes','Apontamentos','Atividades','UsuariosSetores','Usuarios','Cadernos','Setores','AreasFabrica','Entressafras'] as $alias)Access::table($alias)->deleteAll([]);
        $users=Access::table('Usuarios');$stamp='2026-10-14 12:00:00';
        foreach(['admin'=>'ADMIN_PCM','pcm'=>'PCM'] as $property=>$profile)$this->$property=(int)$users->saveOrFail(Access::entity($users,['nome'=>$profile,'login'=>'semana-'.$property,'senha_hash'=>password_hash('teste123',PASSWORD_DEFAULT),'perfil'=>$profile,'ativo'=>true,'created'=>$stamp,'modified'=>$stamp]))->id;
        $seasons=Access::table('Entressafras');$this->season=(int)$seasons->saveOrFail($seasons->newEntity(['nome'=>'Semanas teste','data_inicio'=>'2026-10-14','data_fim'=>'2026-11-02','status'=>'ativa']))->id;
        $areas=Access::table('AreasFabrica');$this->area=(int)$areas->saveOrFail(Access::entity($areas,['nome'=>'MOENDA','entressafra_id'=>$this->season]))->id;
        $this->other=(int)$areas->saveOrFail(Access::entity($areas,['nome'=>'CALDEIRARIA','entressafra_id'=>$this->season]))->id;
        $sectors=Access::table('Setores');$sector=$sectors->saveOrFail($sectors->newEntity(['nome'=>'Elétrica','ativo'=>true,'area_totvs'=>'ELETRI','filial_totvs'=>'01']));
        $books=Access::table('Cadernos');$this->book=(int)$books->saveOrFail($books->newEntity(['nome'=>'Caderno principal','entressafra_id'=>$this->season,'setor_id'=>$sector->id,'area_curva_id'=>$this->area,'ativo'=>true]))->id;
        $activities=Access::table('Atividades');
        foreach([100,80,50,20] as $i=>$percentage) {
            $number=sprintf('%06d',$i+1);
            $this->orders[]=(int)$activities->saveOrFail(Access::entity($activities,['entressafra_id'=>$this->season,'caderno_id'=>$this->book,'setor_executante_id'=>$sector->id,'area_executante_totvs'=>'ELETRI','identificacao_setor'=>'area_totvs','os_chave'=>\App\Integration\Totvs\Orders::key('01',$number),'os_numero'=>$number,'os_filial'=>'01','servico'=>'ENTRESSAFRA','bem'=>'BEM','situacao_totvs'=>'L','disponivel_totvs'=>true,'snapshot_totvs'=>'{}','criado_por'=>$this->admin,'created'=>$stamp,'modified'=>$stamp]))->id;
        }
        $db=$activities->getConnection();$db->insert('evolucao_semanas',['entressafra_id'=>$this->season,'referencia'=>'2026-10-19']);$this->week=(int)$db->execute('SELECT id FROM evolucao_semanas WHERE entressafra_id=?',[$this->season])->fetch('assoc')['id'];
        foreach([100,80,50,20] as $i=>$value)$this->record($this->orders[$i],$value,1,'2026-10-19 12:00:00');
        PeriodoContexto::set($this->season);$this->auth($this->admin);$this->enableCsrfToken('PCM_ENTRESSAFRA_CSRF');
    }
    protected function tearDown(): void { PeriodoContexto::set(null);Access::table('Atividades')->getConnection()->execute('DELETE FROM mecanica_curva_versoes');parent::tearDown(); }
    public function testConsolidacaoMoendaPreservaHistoricoPesosELancamentos(): void
    {
        $db=Access::table('Atividades')->getConnection();
        $today=new \DateTimeImmutable('today',new \DateTimeZone('America/Sao_Paulo'));
        $cut=$today->format('Y-m-d');
        $before=$today->modify('-1 day')->format('Y-m-d');
        $db->begin();
        try {
            $db->update('entressafras',['data_inicio'=>$today->modify('-30 days')->format('Y-m-d'),
                'data_fim'=>$today->modify('+30 days')->format('Y-m-d')],['id'=>$this->season]);
            $db->update('cadernos',['nome'=>'MOENDA'],['id'=>$this->book]);
            $map=json_decode(file_get_contents(RESOURCES.'moenda-2026-2027.json'),true,512,JSON_THROW_ON_ERROR);
            $ids=[];
            foreach ($map as $rows) {
                foreach ($rows as $number=>$pct) {
                    if (!in_array($number,['005781','005812','005903','005929','005950'],true)) {
                        $ids[$number]=$this->duplicateOrder($number,'01');
                    }
                }
            }
            $this->assertCount(329,$ids);
            $alias=$this->duplicateOrder('006539','01');
            $this->duplicateOrder('005952','01');
            $other=$this->duplicateOrder('006643','01');
            $db->update('atividades',['caderno_id'=>null,'area_curva_id'=>$this->other],['id'=>$ids['005599']]);
            $activate=fn()=>\App\Service\ConsolidacaoMoenda::ativar($this->admin,$this->season,$this->book,$cut,true,true);
            $activate();$activate();
            $curve=new \App\Service\Curva();
            [$where,$params]=$curve->scope($this->season,(string)$this->other);
            $this->assertSame([$ids['005599']],array_map('intval',array_column($curve->roster($where,$params,$before),'id')));
            $this->assertSame([],$curve->roster($where,$params,$cut));
            [$where,$params]=$curve->scope($this->season,(string)$this->area);
            $current=array_column($curve->roster($where,$params,$cut),null,'os_numero');
            $this->assertCount(18,$current); // 13 principais, uma avulsa e quatro O.S. da fixture.
            $this->assertEquals(339,array_sum(array_column($current,'peso')));
            $this->assertArrayHasKey('006643',$current);
            $this->assertArrayNotHasKey('006539',$current);
            $this->assertSame($this->book,(int)Access::table('Atividades')->get($ids['005599'])->caderno_id);
            $history=new \App\Service\Evolucao();
            $initial=1800/19;
            $this->assertEquals(0,$history->state($ids['005599'],$before)['percentual']);
            $this->assertEqualsWithDelta($initial,$history->state($ids['005599'],$cut)['percentual'],1e-9);
            $this->assertEqualsWithDelta((11398+250)/339,$curve->report($this->season,(string)$this->area)['metrics']['realizado'],0.0001);
            $this->assertEqualsWithDelta((11398+250)/339,(new CurvaSemanal())->report($this->season,$this->area,$today,$cut)['latest']['realizado'],0.0001);
            foreach ([$alias,$other,$ids['005579']] as $id) {
                try {
                    $history->saveBatch($this->admin,$this->season,$cut,[['atividade_id'=>$id,'percentual'=>100,'revisao'=>0]],bin2hex(random_bytes(16)));
                    $this->fail('A gravação fora da principal deveria ser bloqueada.');
                } catch (\DomainException $e) {
                    $this->assertStringContainsString('restrita às principais',$e->getMessage());
                }
            }
            $history->saveBatch($this->admin,$this->season,$cut,[['atividade_id'=>$ids['005599'],'percentual'=>99,'revisao'=>0]],bin2hex(random_bytes(16)));
            $this->assertEquals(99,$history->state($ids['005599'],$cut)['percentual']);
            $this->assertEqualsWithDelta((11398+250-1800+19*99)/339,$curve->report($this->season)['metrics']['realizado'],0.0001);
            $grade=new \App\Service\EvolucaoSemanal($today);
            $weeks=$grade->weeks($this->season);
            $week=end($weeks);
            $record=$history->state($ids['005599'],$cut)['registro'];
            $row=['atividade_id'=>$ids['005599'],'referencia'=>$week['fim'],'percentual'=>100,
                'base'=>99,'revisao'=>1,'base_registro'=>$record['id']];
            $saved=$grade->save($this->admin,$this->season,$this->area,[$row],bin2hex(random_bytes(16)));
            $this->assertSame(1,$saved['quantidade']);
            $this->assertEquals(100,(new \App\Service\Evolucao())->state($ids['005599'],$cut)['percentual']);
            $closed=(new CurvaSemanal())->close($this->admin,$this->season,$this->area,$week['referencia'],null,null,$today->modify('+7 days'));
            $snapshot=$this->content($closed);
            $this->assertEqualsWithDelta((11398+250-1800+19*100)/339,$snapshot['realizado'],1e-6);
            $this->assertEquals(339,array_sum(array_column($snapshot['ordens'],'peso')));
            $this->assertSame(18,$snapshot['quantidade']);
        } finally {
            $db->rollback();
        }
    }

    private function auth(int $id): void
    {
        $actor=Access::actor($id);$this->session(['Periodo'=>['id'=>$this->season,'usuario_id'=>$id],'Auth'=>['id'=>$id,'stamp'=>hash('sha256',$actor->senha_hash),'last'=>time()]]);
    }
    private function record(int $order,float $value,int $revision,string $created): void
    {
        Access::table('Atividades')->getConnection()->insert('evolucao_registros',['atividade_id'=>$order,'semana_id'=>$this->week,'percentual'=>$value,'revisao'=>$revision,'usuario_id'=>$this->admin,'observacoes'=>'Teste isolado','motivo'=>'Teste','created'=>$created]);
    }
    private function content(int $id): array { return json_decode(Access::table('EvolucaoVersoes')->get($id)->conteudo,true,512,JSON_THROW_ON_ERROR); }
    private function autoCalendar(int $area, string $start='2026-10-14',string $end='2026-11-02'): void
    {
        $table=Access::table('CalendariosOperacionais');$table->saveOrFail(Access::entity($table,['entressafra_id'=>$this->season,'chave'=>'area:'.$area,'area_fabrica_id'=>$area,'data_inicio'=>$start,'data_fim'=>$end,'inicio_confirmado'=>true,'dias_semana'=>'[1,2,3,4,5,6,7]']));
    }
    private function mechanical(): \App\Service\CurvaMecanica
    {
        $table=Access::table('AreasFabrica');$row=$table->get($this->area);$row->nome='MECÂNICA';$table->saveOrFail($row);
        $this->autoCalendar($this->area);return new \App\Service\CurvaMecanica();
    }
    private function duplicateOrder(string $number,string $branch,array $extra=[]): int
    {
        $table=Access::table('Atividades');$data=$table->get($this->orders[0])->toArray();unset($data['id']);
        return (int)$table->saveOrFail(Access::entity($table,array_replace($data,['os_numero'=>$number,'os_filial'=>$branch,'os_chave'=>\App\Integration\Totvs\Orders::key($branch,$number)],$extra)))->id;
    }
    public function testMechanicalGroupsPartitionAllOrdersAndKeepSimpleMeanIncludingZero(): void
    {
        $service=$this->mechanical();$db=Access::table('Atividades')->getConnection();
        $records=$db->execute('SELECT * FROM evolucao_registros ORDER BY id')->fetchAll('assoc');
        $id=$service->save($this->admin,$this->season,$this->area,[$this->orders[0],$this->orders[2]],'',0);
        $this->assertGreaterThan(0,$id);$this->assertSame(['redutores'=>2,'bombas'=>2,'geral'=>4],$service->counts($this->season,$this->area));
        $curve=new \App\Service\Curva();$red=$curve->report($this->season,(string)$this->area,'',1,false,'redutores');$pumps=$curve->report($this->season,(string)$this->area,'',1,false,'bombas');
        $this->assertSame(50.0,$red['metrics']['simples']);$this->assertSame(75.0,$pumps['metrics']['simples']);
        $redIds=array_column($red['details'],'id');$pumpIds=array_column($pumps['details'],'id');
        $this->assertSame([],array_intersect($redIds,$pumpIds));$this->assertCount(4,array_unique([...$redIds,...$pumpIds]));
        $this->assertSame(62.5,$curve->report($this->season,(string)$this->area)['metrics']['simples']);
        $this->assertSame($records,$db->execute('SELECT * FROM evolucao_registros ORDER BY id')->fetchAll('assoc'));
        $this->record($this->orders[0],0,2,'2026-11-10 10:00:00');
        $now=new \DateTimeImmutable('2026-11-10T12:00:00-03:00');
        $report=(new CurvaSemanal())->report($this->season,$this->area,$now,null,'automatica','bombas');
        $this->assertSame(25.0,$report['latest']['realizado']);$this->assertSame(2,$report['group_count']);
        $this->assertSame(50.0,(new CurvaSemanal())->report($this->season,$this->area,$now,null,'automatica','redutores')['latest']['realizado']);
    }
    public function testMechanicalRemovalReturnsOrderToRedutoresAndAuditsWholeVersions(): void
    {
        $service=$this->mechanical();$base=$service->save($this->admin,$this->season,$this->area,[],'000001, 000003',0);
        $next=$service->save($this->admin,$this->season,$this->area,[$this->orders[2]],'',$base);
        $this->assertGreaterThan($base,$next);$this->assertSame([$this->orders[2]],$service->bombaIds($this->season,$this->area));
        $this->assertSame(['redutores'=>3,'bombas'=>1,'geral'=>4],$service->counts($this->season,$this->area));
        $versions=$service->versions($this->season,$this->area);$this->assertCount(2,$versions);
        $content=json_decode($versions[1]['conteudo'],true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('000001',$content[0]['os_numero']);$this->assertSame('01',$content[0]['os_filial']);
        $this->assertSame($this->season,$content[0]['entressafra_id']);
        $this->assertSame(2,Access::table('Auditorias')->find()->where(['acao'=>'mecanica_bombas_classificacao'])->count());
        $this->assertSame($next,$service->save($this->admin,$this->season,$this->area,[$this->orders[2]],'',$next));
        $this->assertCount(2,$service->versions($this->season,$this->area));
    }
    public function testMechanicalListRejectsAmbiguousBranchesAndPreservesLeadingZeros(): void
    {
        $service=$this->mechanical();$otherBranch=$this->duplicateOrder('000001','02');
        try{$service->save($this->admin,$this->season,$this->area,[],'000001',0);$this->fail('Número ambíguo aceito.');}
        catch(\DomainException $e){$this->assertStringContainsString('ambígua',$e->getMessage());}
        $this->assertNull($service->version($this->season,$this->area));
        $id=$service->save($this->admin,$this->season,$this->area,[],'01/000001; 01/000002',0);
        $this->assertSame([$this->orders[0],$this->orders[1]],$service->bombaIds($this->season,$this->area));
        $this->assertNotContains($otherBranch,$service->bombaIds($this->season,$this->area));
        try{$service->save($this->admin,$this->season,$this->area,[],'1',$id);$this->fail('Zeros descartados.');}
        catch(\DomainException $e){$this->assertStringContainsString('Não encontrada',$e->getMessage());}
        $this->assertSame($id,(int)$service->version($this->season,$this->area)['id']);
    }
    public function testMechanicalInvalidSectorAndCorrectiveCannotPartiallySave(): void
    {
        $service=$this->mechanical();$foreign=$this->duplicateOrder('900001','01',['area_curva_id'=>$this->other]);
        $corrective=$this->duplicateOrder('900002','01',['tipo_planejamento'=>\App\Service\Planejamento::CORRETIVA]);
        foreach([[$foreign],[$corrective]] as $ids){
            try{$service->save($this->admin,$this->season,$this->area,$ids,'000001',0);$this->fail('O.S. fora do escopo aceita.');}
            catch(\DomainException $e){$this->assertStringContainsString('inválida',$e->getMessage());}
        }
        try{$service->save($this->admin,$this->season,$this->area,[],'000001;900001;900002;999999',0);$this->fail('Lista inválida aceita.');}
        catch(\DomainException $e){foreach(['900001','900002','999999'] as $number)$this->assertStringContainsString($number,$e->getMessage());}
        $this->assertNull($service->version($this->season,$this->area));
        $this->assertSame(4,$service->counts($this->season,$this->area)['redutores']);
    }
    public function testMechanicalHistoricalMembershipAndPercentagesIgnoreLaterChanges(): void
    {
        $service=$this->mechanical();$db=Access::table('Atividades')->getConnection();$order=Access::table('Atividades')->get($this->orders[0]);
        $content=[['atividade_id'=>$this->orders[0],'entressafra_id'=>$this->season,'os_filial'=>$order->os_filial,'os_chave'=>$order->os_chave,'os_numero'=>$order->os_numero]];
        $db->insert('mecanica_curva_versoes',['entressafra_id'=>$this->season,'area_curva_id'=>$this->area,'usuario_id'=>$this->admin,'usuario_nome'=>'ADMIN_PCM','conteudo'=>json_encode($content,JSON_THROW_ON_ERROR),'grupo_manual'=>'bombas','created'=>'2026-11-09 10:00:00']);
        $base=(int)$service->version($this->season,$this->area)['id'];$now=new \DateTimeImmutable('2026-11-10T12:00:00-03:00');$curve=new CurvaSemanal();
        $historic=$curve->report($this->season,$this->area,$now,'2026-11-09','automatica','bombas');
        $this->assertSame(100.0,$historic['latest']['realizado']);
        $service->save($this->admin,$this->season,$this->area,[$this->orders[1]],'',$base);
        $this->record($this->orders[0],5,2,'2026-11-10 10:00:00');
        $this->assertSame($historic,$curve->report($this->season,$this->area,$now,'2026-11-09','automatica','bombas'));
        $this->assertSame(80.0,$curve->report($this->season,$this->area,$now,null,'automatica','bombas')['latest']['realizado']);
        $this->assertSame(50.0,$curve->report($this->season,$this->area,$now,'2026-11-09','automatica','redutores')['latest']['realizado']);
        $beforeFirst=$curve->report($this->season,$this->area,$now,'2026-11-08','automatica','bombas');
        $this->assertSame(0,$beforeFirst['group_count']);$this->assertNull($beforeFirst['latest']['realizado']);
    }
    public function testMechanicalClassificationIsAdminOnlyAndRejectsStaleSelection(): void
    {
        $service=$this->mechanical();
        try{$service->save($this->pcm,$this->season,$this->area,[$this->orders[0]],'',0);$this->fail('PCM alterou a lista.');}
        catch(\Cake\Http\Exception\ForbiddenException $e){$this->assertStringContainsString('administração',$e->getMessage());}
        $id=$service->save($this->admin,$this->season,$this->area,[$this->orders[0]],'',0);
        try{$service->save($this->admin,$this->season,$this->area,[$this->orders[1]],'',0);$this->fail('Lista obsoleta aceita.');}
        catch(\DomainException $e){$this->assertStringContainsString('outra pessoa',$e->getMessage());}
        $this->assertSame($id,(int)$service->version($this->season,$this->area)['id']);
    }
    public function testMechanicalLegacyRedutoresAreNotReinterpretedAsBombas(): void
    {
        $service=$this->mechanical();$db=Access::table('Atividades')->getConnection();$order=Access::table('Atividades')->get($this->orders[0]);
        $content=json_encode([['atividade_id'=>$this->orders[0],'entressafra_id'=>$this->season,'os_filial'=>$order->os_filial,'os_chave'=>$order->os_chave,'os_numero'=>$order->os_numero]],JSON_THROW_ON_ERROR);
        $db->insert('mecanica_curva_versoes',['entressafra_id'=>$this->season,'area_curva_id'=>$this->area,'usuario_id'=>$this->admin,'usuario_nome'=>'Admin legado','conteudo'=>$content,'created'=>'2026-11-09 12:00:00']);
        $legacy=$service->version($this->season,$this->area);
        $this->assertSame('redutores',$legacy['grupo_manual']);
        $this->assertSame([$this->orders[0]],$service->redutorIds($this->season,$this->area));
        $this->assertSame(array_slice($this->orders,1),$service->bombaIds($this->season,$this->area));
        $url='/curva-s/bombas?area_id='.$this->area;$this->get($url);$this->assertResponseOk();$this->assertResponseContains('regra antiga de Redutores');
        $doc=new \DOMDocument();@$doc->loadHTML((string)$this->_response->getBody());$xp=new \DOMXPath($doc);
        $checked=[];foreach($xp->query('//input[@name="ordens[]" and @checked]') as $input)$checked[]=(int)$input->getAttribute('value');
        $this->assertSame(array_slice($this->orders,1),$checked);
        // Saving the preselected complement preserves all memberships and creates an explicit Bombas version.
        $next=$service->save($this->admin,$this->season,$this->area,$checked,'',(int)$legacy['id']);
        $this->assertGreaterThan((int)$legacy['id'],$next);$this->assertSame('bombas',$service->version($this->season,$this->area)['grupo_manual']);
        $this->assertSame([$this->orders[0]],$service->redutorIds($this->season,$this->area));
        $this->assertSame($legacy,$service->versions($this->season,$this->area)[1]);
        $audit=Access::table('Auditorias')->find()->where(['acao'=>'mecanica_bombas_classificacao'])->firstOrFail();
        $this->assertSame('redutores',json_decode($audit->antes,true,512,JSON_THROW_ON_ERROR)['grupo_manual']);
        // Same JSON as a legacy selection must still create a new version with the new meaning.
        $service->save($this->admin,$this->season,$this->area,[$this->orders[0]],'',$next);
        $this->assertSame([$this->orders[0]],$service->bombaIds($this->season,$this->area));
        $this->assertSame([$this->orders[0]],$service->redutorIds($this->season,$this->area,'2026-11-10 02:59:59'));
    }
    public function testMechanicalEmptyBombasAndStaleFormsCannotInvertAssignments(): void
    {
        $service=$this->mechanical();$this->assertSame(['redutores'=>4,'bombas'=>0,'geral'=>4],$service->counts($this->season,$this->area));
        $url='/curva-s/bombas?area_id='.$this->area;
        $this->post($url,['base'=>'0','ordens'=>[$this->orders[0]],'lista_completa'=>'1']);$this->assertResponseOk();$this->assertResponseContains('regra antiga');
        $this->assertNull($service->version($this->season,$this->area));
        $this->get('/curva-s/redutores?area_id='.$this->area);$this->assertResponseCode(302);
        $this->post('/curva-s/redutores?area_id='.$this->area,['base'=>'0','ordens'=>[$this->orders[0]],'lista_completa'=>'1']);
        $this->assertGreaterThanOrEqual(400,$this->_response->getStatusCode());
        $this->assertNull($service->version($this->season,$this->area));
        $base=$service->save($this->admin,$this->season,$this->area,[$this->orders[0]],'',0);
        $service->save($this->admin,$this->season,$this->area,[],'',$base);
        $this->assertSame(['redutores'=>4,'bombas'=>0,'geral'=>4],$service->counts($this->season,$this->area));
    }
    public function testMechanicalGroupDoesNotUseGeneralPublishedSnapshotsOrChangeOtherSectors(): void
    {
        $service=$this->mechanical();$curve=new CurvaSemanal();$snapshot=$curve->close($this->admin,$this->season,$this->area,'2026-10-27');$published=$this->content($snapshot);
        $service->save($this->admin,$this->season,$this->area,[$this->orders[0]],'',0);
        $now=new \DateTimeImmutable('2026-11-10T12:00:00-03:00');
        $red=$curve->report($this->season,$this->area,$now,null,'semanal','bombas');
        $this->assertSame(100.0,$red['points'][1]['realizado']);$this->assertNull($red['points'][1]['versao_id']);
        $this->assertSame($published,$this->content($snapshot));
        $this->assertSame(62.5,$curve->report($this->season,$this->area,$now,null,'semanal','geral')['latest']['realizado']);
        $other=$curve->report($this->season,$this->other,$now);$this->assertSame('geral',$other['group']);
        $this->expectException(\DomainException::class);$curve->report($this->season,$this->other,$now,null,'semanal','redutores');
    }
    public function testMechanicalHttpManagementFiltersAndReadonlyPermissions(): void
    {
        $this->mechanical();$url='/curva-s/bombas?area_id='.$this->area;
        $this->get($url);$this->assertResponseOk();$this->assertResponseContains('Gerenciar O.S. de Bombas');$this->assertResponseContains('000001');
        if(getenv('CURVA_MECANICA_PREVIEW'))file_put_contents(TMP.'mecanica-bombas-preview.html',(string)$this->_response->getBody());
        $this->post($url,['base'=>'0','ordens'=>[$this->orders[0]],'lista'=>'000003','lista_completa'=>'1','grupo_manual'=>'bombas']);$this->assertResponseCode(302);
        $this->get('/controle-pcm?area_id='.$this->area.'&grupo=redutores&exibicao=automatica&corte=2026-11-09');$this->assertResponseOk();$this->assertResponseContains('data-mechanical-curves');$this->assertResponseContains('Mecânica — Redutores');$this->assertResponseContains('name="grupo"');
        $this->get('/controle-pcm?area_id='.$this->area.'&grupo=bombas');$this->assertResponseOk();$this->assertResponseContains('Mecânica — Bombas');
        if(getenv('CURVA_MECANICA_PREVIEW'))file_put_contents(TMP.'curva-mecanica-preview.html',(string)$this->_response->getBody());
        $this->get('/controle-pcm?area_id='.$this->other.'&grupo=redutores');$this->assertResponseOk();$this->assertResponseNotContains('data-mechanical-curves');
        $this->auth($this->pcm);$this->get($url);$this->assertResponseCode(403);
        $this->post($url,['base'=>'0','ordens'=>[],'lista'=>'','lista_completa'=>'1','grupo_manual'=>'bombas']);$this->assertResponseCode(403);
        $this->get('/controle-pcm?area_id='.$this->area.'&grupo=redutores');$this->assertResponseOk();$this->assertResponseNotContains('Gerenciar O.S. de Bombas');
    }
    public function testMechanicalClassificationIsIsolatedBySeasonAndOrderIdentity(): void
    {
        $service=$this->mechanical();$service->save($this->admin,$this->season,$this->area,[$this->orders[0]],'',0);
        PeriodoContexto::set(null);
        $seasons=Access::table('Entressafras');$season=(int)$seasons->saveOrFail($seasons->newEntity(['nome'=>'Outra','data_inicio'=>'2026-10-14','data_fim'=>'2026-11-02','status'=>'ativa']))->id;
        $areas=Access::table('AreasFabrica');$area=(int)$areas->saveOrFail(Access::entity($areas,['nome'=>'MECANICA','entressafra_id'=>$season]))->id;
        $id=$this->duplicateOrder('000001','01',['entressafra_id'=>$season,'caderno_id'=>null,'area_curva_id'=>$area]);
        PeriodoContexto::set($season);
        $this->assertSame(['redutores'=>1,'bombas'=>0,'geral'=>1],$service->counts($season,$area));
        $service->save($this->admin,$season,$area,[$id],'',0);$this->assertSame([$id],$service->bombaIds($season,$area));
        try{$service->save($this->admin,$season,$area,[$this->orders[0]],'',(int)$service->version($season,$area)['id']);$this->fail('O.S. de outra entressafra aceita.');}
        catch(\DomainException $e){$this->assertStringContainsString('inválida',$e->getMessage());}
    }
    public function testMeetingPeriodsAreConsecutiveAndSwitchAtYearBoundary(): void
    {
        $points=CurvaSemanal::periods('2026-10-05','2027-02-01','automatica');
        $this->assertSame('2026-10-19',$points[0]['fim']);
        foreach($points as $i=>$point){
            if($i)$this->assertSame((new \DateTimeImmutable($points[$i-1]['fim']))->modify('+1 day')->format('Y-m-d'),$point['inicio']);
            $this->assertLessThanOrEqual(str_starts_with($point['inicio'],'2026')?14:6,(int)(new \DateTimeImmutable($point['inicio']))->diff(new \DateTimeImmutable($point['fim']))->format('%a'));
        }
        $january=array_values(array_filter($points,fn($p)=>str_starts_with($p['inicio'],'2027')));
        $this->assertSame('2027-01-01',$january[0]['inicio']);$this->assertSame('2027-01-04',$january[0]['fim']);
        $this->assertSame('2027-02-01',end($points)['fim']);
    }
    public function testHistoricalCutoffRejectsLaterInsertionsAndCorrectionsIncludingTimezone(): void
    {
        $this->autoCalendar($this->area);$service=new CurvaSemanal();$now=new \DateTimeImmutable('2026-11-10T12:00:00-03:00');
        $before=$service->report($this->season,$this->area,$now,'2026-10-19','automatica');
        $this->assertSame(62.5,$before['latest']['realizado']);
        // 02:59:59 UTC is still Monday in São Paulo; 03:00 UTC is Tuesday.
        $this->record($this->orders[0],40,2,'2026-10-20 02:59:59');
        $expected=$service->report($this->season,$this->area,$now,'2026-10-19','automatica');
        $this->assertSame(47.5,$expected['latest']['realizado']);
        $this->record($this->orders[0],100,3,'2026-10-20 03:00:00');
        $this->assertSame($expected,$service->report($this->season,$this->area,$now,'2026-10-19','automatica'));
        foreach($expected['points'] as $point)if($point['inicio']>'2026-10-19')$this->assertNull($point['realizado']);
        $this->assertSame('2026-10-19T23:59:59',$expected['latest']['data']);
        $this->assertSame(62.5,$service->report($this->season,$this->area,$now)['latest']['realizado']);
        $cut=$service->report($this->season,$this->area,$now,'2026-11-09','automatica');
        $db=Access::table('Atividades')->getConnection();
        $db->insert('evolucao_semanas',['entressafra_id'=>$this->season,'referencia'=>'2026-11-02']);
        $week=(int)$db->execute('SELECT id FROM evolucao_semanas WHERE entressafra_id=? AND referencia=?',[$this->season,'2026-11-02'])->fetch('assoc')['id'];
        $db->insert('evolucao_registros',['atividade_id'=>$this->orders[0],'semana_id'=>$week,'percentual'=>100,'revisao'=>1,'usuario_id'=>$this->admin,'observacoes'=>'Teste de inserção retroativa','motivo'=>'Teste','created'=>'2026-11-10 10:00:00']);
        $this->record($this->orders[1],100,2,'2026-11-10 10:00:00');
        $this->assertSame($cut,$service->report($this->season,$this->area,$now,'2026-11-09','automatica'));
        $this->assertSame(67.5,$service->report($this->season,$this->area,$now)['latest']['realizado']);
    }
    public function testForecastFollowsProgrammedCurveAndHonorsRevisionCutoff(): void
    {
        $table = Access::table('Entressafras');
        $season = $table->get($this->season);
        $season->data_fim = '2026-12-14';
        $table->saveOrFail($season);
        $this->autoCalendar($this->area,'2026-10-14','2026-12-14');
        $curve = new CurvaSemanal();
        $now = new \DateTimeImmutable('2026-11-10T12:00:00-03:00');
        $read = fn($mode, $cut) => $curve->report($this->season,$this->area,$now,$cut,$mode)['points'];
        $initial = $read('automatica','2026-11-02');
        $initialActual = array_values(array_filter($initial,fn($p)=>$p['realizado']!==null));
        $initialAnchor = end($initialActual);
        $this->assertSame($initialAnchor['realizado'],$initialAnchor['tendencia']);
        $db = $table->getConnection();
        foreach (['2026-10-26'=>28,'2026-11-02'=>40] as $day=>$value) {
            $db->insert('evolucao_semanas',['entressafra_id'=>$this->season,'referencia'=>$day]);
            $this->week = (int)$db->execute('SELECT id FROM evolucao_semanas WHERE entressafra_id=? AND referencia=?',[$this->season,$day])->fetch()[0];
            $this->record($this->orders[3],$value,1,$day.' 12:00:00');
        }
        foreach (['automatica','semanal'] as $mode) {
            $points = $read($mode,'2026-11-02');
            $anchor = array_values(array_filter($points,fn($p)=>$p['realizado']!==null));
            $anchor = end($anchor);
            $anchorIndex = array_key_last(array_filter($points,fn($p)=>$p['realizado']!==null));
            $this->assertSame(67.5,$anchor['realizado']);
            $this->assertSame($anchor['realizado'],$anchor['tendencia']);
            foreach ($points as $index=>$point) if($index<$anchorIndex)$this->assertNull($point['tendencia']);
            $future = $points[$anchorIndex+1];
            $expected = min(100.,max(0.,$future['programado']+$anchor['realizado']-$anchor['programado']));
            $this->assertEqualsWithDelta($expected,$future['tendencia'],0.000001);
        }
        $before = $read('automatica','2026-11-02');
        $this->record($this->orders[3],60,2,'2026-11-03 03:00:00');
        $this->assertSame($before,$read('automatica','2026-11-02'));
        $this->assertNotEquals(array_column($before,'tendencia'),array_column($read('automatica','2026-11-03'),'tendencia'));
    }

    public function testMechanicalForecastSkipsEmptyPeriodsAndRecomputesRetroactiveChanges(): void
    {
        $mechanical = $this->mechanical();
        $classification = $mechanical->save($this->admin,$this->season,$this->area,[$this->orders[3]],'',0);
        Access::table('Atividades')->getConnection()->execute(
            'UPDATE mecanica_curva_versoes SET created=? WHERE id=?',
            ['2026-10-19 12:00:00',$classification],
        );
        $season = Access::table('Entressafras')->get($this->season);
        $season->data_fim = '2026-12-14';
        Access::table('Entressafras')->saveOrFail($season);
        $calendars = Access::table('CalendariosOperacionais');
        $calendar = $calendars->find()->where(['area_fabrica_id'=>$this->area])->firstOrFail();
        $calendar->data_fim = '2026-12-14';
        $calendars->saveOrFail($calendar);
        $firstWeek = $this->week;
        $db = $calendars->getConnection();
        $db->insert('evolucao_semanas',['entressafra_id'=>$this->season,'referencia'=>'2026-11-02']);
        $this->week = (int)$db->execute('SELECT id FROM evolucao_semanas WHERE entressafra_id=? AND referencia=?',
            [$this->season,'2026-11-02'])->fetch()[0];
        $this->record($this->orders[3],48,1,'2026-11-02 12:00:00');
        $this->record($this->orders[0],100,2,'2026-11-02 12:00:00');
        $now = new \DateTimeImmutable('2026-11-17T12:00:00-03:00');
        $read = fn($group,$cut) => (new CurvaSemanal())->report($this->season,$this->area,$now,$cut,'semanal',$group)['points'];
        $next = static fn($points) => array_values(array_filter($points,fn($p)=>$p['realizado']===null))[0];
        $before = $read('bombas','2026-11-16');
        $actual = array_values(array_filter($before,fn($p)=>$p['realizado']!==null));
        $anchor = end($actual);
        $this->assertSame($anchor['realizado'],$anchor['tendencia']);
        $future = $next($before);
        $expected = min(100.,max(0.,$future['programado']+$anchor['realizado']-$anchor['programado']));
        $this->assertEqualsWithDelta($expected,$future['tendencia'],0.000001);
        $reducers = $read('redutores','2026-11-16');
        $actual = array_values(array_filter($reducers,fn($p)=>$p['realizado']!==null));
        $anchor = end($actual);
        $future = $next($reducers);
        $expected = min(100.,max(0.,$future['programado']+$anchor['realizado']-$anchor['programado']));
        $this->assertEqualsWithDelta($expected,$future['tendencia'],0.000001);
        $this->week = $firstWeek;
        $this->record($this->orders[3],34,2,'2026-11-17 12:00:00');
        $this->assertSame($before,$read('bombas','2026-11-16'));
        $live = $read('bombas',null);
        $actual = array_filter($live,fn($p)=>$p['realizado']!==null);
        $anchor = end($actual);
        $this->assertSame(48.,$anchor['realizado']);
        $this->assertSame($anchor['realizado'],$anchor['tendencia']);
        $future = $next($live);
        $expected = min(100.,max(0.,$future['programado']+$anchor['realizado']-$anchor['programado']));
        $this->assertEqualsWithDelta($expected,$future['tendencia'],0.000001);
    }

    public function testSectorStartEndAndNotStartedAreIndependent(): void
    {
        $table=Access::table('Entressafras');$row=$table->get($this->season);$row->data_fim='2027-03-01';$table->saveOrFail($row);
        $this->autoCalendar($this->area);$this->autoCalendar($this->other,'2027-01-10','2027-02-01');
        $service=new CurvaSemanal();$now=new \DateTimeImmutable('2026-11-10T12:00:00-03:00');
        $report=$service->report($this->season,$this->other,$now,null,'automatica');
        $this->assertTrue($report['not_started']);$this->assertNull($report['latest']);
        $this->assertSame('2027-01-10',$report['points'][0]['inicio']);
        $this->assertSame('2027-01-10T00:00:00',$report['graph_start']);
        $this->assertSame('2027-02-01',end($report['points'])['fim']);
        $ended=$service->report($this->season,$this->area,$now,null,'automatica');
        $this->assertFalse($ended['not_started']);$this->assertSame(0,$ended['days']['restantes']);
        $this->assertSame('2026-11-02',end($ended['points'])['fim']);
    }
    public function testCutoffControlsSurviveHttpRefreshAndWeeklyMatchesPeriodEnd(): void
    {
        $this->autoCalendar($this->area);$service=new CurvaSemanal();$now=new \DateTimeImmutable('2026-11-10T12:00:00-03:00');
        $weekly=$service->report($this->season,$this->area,$now,'2026-10-28','semanal');
        $automatic=$service->report($this->season,$this->area,$now,'2026-10-28','automatica');
        $this->assertSame($weekly['latest']['realizado'],$automatic['latest']['realizado']);
        $position=\App\Service\ProgramacaoAutomatica::position($service->automaticCalendar($this->season,$this->area),'2026-10-28');
        $this->assertSame($position['programado'],$automatic['latest']['programado']);
        $this->assertSame($position['programado'],$automatic['points'][0]['programado']);
        Access::table('Atividades')->updateAll(['tipo_planejamento'=>'CORRETIVA_NAO_PROGRAMADA'],['id'=>$this->orders[0]]);
        $this->assertSame(50.0,$service->report($this->season,$this->area,$now,'2026-10-28','automatica')['latest']['realizado']);
        $url='/controle-pcm?area_id='.$this->area.'&corte=2026-10-28&exibicao=automatica';
        for($i=0;$i<2;$i++){$this->get($url);$this->assertResponseOk();$this->assertResponseContains('value="2026-10-28"');$this->assertResponseContains('value="automatica" checked');}
        $this->get('/controle-pcm?area_id='.$this->area.'&corte=2026-02-30');$this->assertResponseCode(400);
    }
    public function testAutomaticSectorDurationsDoNotDependOnManualGoalsOrRealized(): void
    {
        $this->autoCalendar($this->area);$this->autoCalendar($this->other,'2026-10-20','2026-10-26');$service=new CurvaSemanal();
        $now=new \DateTimeImmutable('2026-10-27T12:00:00-03:00');
        $this->assertEqualsWithDelta(69.5,$service->report($this->season,$this->area,$now)['points'][1]['programado'],1e-12);
        $this->assertSame(100.,$service->report($this->season,$this->other,$now)['points'][0]['programado']);
        $service->savePlan($this->admin,$this->season,$this->area,['2026-10-27'=>1],'Fixture de meta legada',0);
        Access::table('EvolucaoRegistros')->deleteAll([]);
        $this->assertEqualsWithDelta(69.5,$service->report($this->season,$this->area,$now)['points'][1]['programado'],1e-12);
        $snapshot=$this->content($service->close($this->admin,$this->season,$this->area,'2026-10-27'));
        $this->assertSame(0,$snapshot['realizado']);$this->assertEqualsWithDelta(69.5,$snapshot['programado'],1e-12);$this->assertNull($snapshot['plano_id']);
        $this->assertSame(\App\Service\ProgramacaoAutomatica::VERSION,$snapshot['programacao_automatica']['modelo']);
    }
    public function testZeroFiftyHundredEqualImportanceAndCalendarChangeDoesNotRewriteSnapshots(): void
    {
        $this->autoCalendar($this->area);Access::table('Atividades')->updateAll(['area_curva_id'=>$this->other],['id'=>$this->orders[3]]);
        foreach([0,50,100] as $i=>$percentage)$this->record($this->orders[$i],$percentage,2,'2026-10-19 13:00:00');
        $service=new CurvaSemanal();$id=$service->close($this->admin,$this->season,$this->area,'2026-10-27');
        $before=Access::table('EvolucaoVersoes')->get($id)->conteudo;$snapshot=$this->content($id);
        $this->assertSame(50,$snapshot['realizado']);$this->assertSame(3,$snapshot['quantidade']);
        Access::table('CalendariosOperacionais')->updateAll(['data_fim'=>'2026-10-26'],['area_fabrica_id'=>$this->area]);
        $report=$service->report($this->season,$this->area,new \DateTimeImmutable('2026-10-27T12:00:00-03:00'));
        $this->assertEqualsWithDelta(69.5,$report['points'][1]['programado_apurado'],1e-12);
        $this->assertSame(100.,$report['points'][1]['programado']);$this->assertEqualsWithDelta(-19.5,$report['points'][1]['diferenca'],1e-12);
        $this->assertSame($before,Access::table('EvolucaoVersoes')->get($id)->conteudo);
    }
    public function testLegacyClosingRemainsByteForByteUnchangedAndIsIdentified(): void
    {
        $this->autoCalendar($this->area);$table=Access::table('EvolucaoVersoes');
        $content=['semana'=>2,'inicio'=>'2026-10-20','fim'=>'2026-10-26','referencia'=>'2026-10-27','programado'=>35,'realizado'=>62.5,'quantidade'=>4,'ordens'=>[],'apurado_em'=>'2026-10-27 03:00:00'];
        $row=$table->saveOrFail(Access::entity($table,['entressafra_id'=>$this->season,'area_curva_id'=>$this->area,'tipo'=>'curva_sem','nome'=>'Fechamento legado','conteudo'=>json_encode($content,JSON_THROW_ON_ERROR),'usuario_id'=>$this->admin,'created'=>'2026-10-27 03:00:00','aprovado_por'=>$this->admin,'aprovado_em'=>'2026-10-27 03:00:00','referencia_semanal'=>'2026-10-27','revisao_semanal'=>1]));
        $before=$row->conteudo;$report=(new CurvaSemanal())->report($this->season,$this->area,new \DateTimeImmutable('2026-10-27T12:00:00-03:00'));
        $this->assertSame(35,$report['points'][1]['programado_apurado']);$this->assertSame(27.5,$report['points'][1]['diferenca']);
        $this->assertSame('legado',$report['points'][1]['origem_programado_apurado']);
        $this->assertEqualsWithDelta(69.5,$report['points'][1]['programado'],1e-12);$this->assertSame($before,$table->get($row->id)->conteudo);
    }
    public function testWeeklyEvolutionAndFutureRealizationAreSeparateFromProjection(): void
    {
        $this->autoCalendar($this->area);$service=new CurvaSemanal();
        $service->close($this->admin,$this->season,$this->area,'2026-10-20');
        foreach($this->orders as $order)$this->record($order,100,2,'2026-10-26 12:00:00');
        $service->close($this->admin,$this->season,$this->area,'2026-10-27');
        $service->close($this->admin,$this->season,$this->area,'2026-11-03',now:new \DateTimeImmutable('2026-11-03T12:00:00-03:00'));
        $report=$service->report($this->season,$this->area,new \DateTimeImmutable('2026-10-27T12:00:00-03:00'));
        // Revision 2 is effective in the first week, so both live positions are now 100%.
        $this->assertSame(0.0,$report['latest']['evolucao_semanal']);$this->assertSame(100.0,$report['points'][0]['realizado']);$this->assertSame(62.5,$report['points'][0]['realizado_publicado']);$this->assertSame(100.,$report['points'][2]['realizado']);
        $position=\App\Service\ProgramacaoAutomatica::position($service->automaticCalendar($this->season,$this->area),'2026-10-27');
        $this->assertSame($position['programado'],$report['points'][2]['programado']);
    }
    public function testTuesdayWeeksPartialStartAndFinalWeek(): void
    {
        $weeks=CurvaSemanal::weeks('2026-10-14','2026-11-02');
        $this->assertSame(['semana'=>1,'inicio'=>'2026-10-14','fim'=>'2026-10-19','referencia'=>'2026-10-20'],$weeks[0]);
        $this->assertSame(['semana'=>2,'inicio'=>'2026-10-20','fim'=>'2026-10-26','referencia'=>'2026-10-27'],$weeks[1]);
        $this->assertSame('2026-11-03',$weeks[2]['referencia']);
        $this->assertSame('2026-10-27',CurvaSemanal::weeks('2026-10-20','2026-10-21')[0]['referencia']);
        $this->assertSame('2026-10-21',CurvaSemanal::weeks('2026-10-20','2026-10-21')[0]['fim']);
    }
    public function testSimpleAverageNoWeightsNoGoalsNoHistoryMutationAndIdempotence(): void
    {
        $service=new CurvaSemanal();$before=Access::table('Atividades')->getConnection()->execute('SELECT * FROM evolucao_registros ORDER BY id')->fetchAll('assoc');
        $id=$service->close($this->admin,$this->season,$this->area,'2026-10-27');$snapshot=$this->content($id);
        $this->assertSame(62.5,$snapshot['realizado']);$this->assertSame(4,$snapshot['quantidade']);$this->assertNull($snapshot['programado']);
        $this->assertSame('2026-10-27 02:59:59',$snapshot['corte_utc']);
        $this->assertSame($id,$service->close($this->admin,$this->season,$this->area,'2026-10-27'));
        $this->assertSame(1,Access::table('EvolucaoVersoes')->find()->where(['tipo'=>'curva_sem'])->count());
        $this->assertSame($before,Access::table('Atividades')->getConnection()->execute('SELECT * FROM evolucao_registros ORDER BY id')->fetchAll('assoc'));
        $report=$service->report($this->season,$this->area,new \DateTimeImmutable('2026-10-27T12:00:00-03:00'));
        $this->assertNull($report['latest']['diferenca']);$this->assertNull($report['latest']['tendencia']);
    }
    public function testZeroMissingUniqueRosterAndMainSector(): void
    {
        Access::table('EvolucaoRegistros')->deleteAll(['atividade_id'=>$this->orders[0]]);
        // Secondary associations do not multiply the primary sector's roster.
        $links=Access::table('CadernosAreas');$links->saveOrFail(Access::entity($links,['caderno_id'=>$this->book,'area_id'=>$this->other,'entressafra_id'=>$this->season]));
        Access::table('Atividades')->updateAll(['area_curva_id'=>$this->other],['id'=>$this->orders[3]]);
        $service=new CurvaSemanal();$snapshot=$this->content($service->close($this->admin,$this->season,$this->area,'2026-10-27'));
        $this->assertSame(3,$snapshot['quantidade']);$this->assertEqualsWithDelta(130/3,$snapshot['realizado'],1e-12);
        $this->assertSame(0,$snapshot['ordens'][0]['percentual']);$this->assertNull($snapshot['ordens'][0]['registro_id']);
        $other=$this->content($service->close($this->admin,$this->season,$this->other,'2026-10-27'));$this->assertSame(1,$other['quantidade']);$this->assertSame(20,$other['realizado']);
    }
    public function testMondayCutoffAndLaterBackdatedRecordsCannotChangeConsolidation(): void
    {
        $this->record($this->orders[0],90,2,'2026-10-27 02:59:59');$this->record($this->orders[0],10,3,'2026-10-27 03:00:00');
        $service=new CurvaSemanal();$id=$service->close($this->admin,$this->season,$this->area,'2026-10-27');
        $this->assertSame(60,$this->content($id)['realizado']);
        $this->record($this->orders[1],0,2,'2026-10-27 12:00:00');
        $this->assertSame($id,$service->close($this->admin,$this->season,$this->area,'2026-10-27'));
        $this->assertSame(60,$this->content($id)['realizado']);
        Access::table('Atividades')->updateAll(['area_curva_id'=>$this->other],['id'=>$this->orders[0]]);
        $new=$service->close($this->admin,$this->season,$this->area,'2026-10-27','Correção retroativa autorizada',$id,new \DateTimeImmutable('2026-10-28T12:00:00-03:00'));
        $corrected=$this->content($new);$this->assertSame(20,$corrected['realizado']);$this->assertSame(4,$corrected['quantidade']);$this->assertSame($id,$corrected['anterior']);
        $this->assertSame(60,$this->content($id)['realizado']);$this->assertSame(2,(int)Access::table('EvolucaoVersoes')->get($new)->revisao_semanal);
        $this->expectException(\DomainException::class);$service->close($this->admin,$this->season,$this->area,'2026-10-27','Tentativa com versão antiga',$id);
    }
    public function testPlansAreIndependentVersionedMonotonicAndDoNotRewriteClosures(): void
    {
        $service=new CurvaSemanal();$id=$service->savePlan($this->admin,$this->season,$this->area,['2026-10-20'=>5,'2026-10-27'=>35],'Plano inicial',0);
        $closed=$service->close($this->admin,$this->season,$this->area,'2026-10-27');$this->assertNull($this->content($closed)['programado']);
        $service->savePlan($this->admin,$this->season,$this->area,['2026-10-20'=>10,'2026-10-27'=>40,'2026-11-03'=>100],'Nova programação',$id);
        $this->assertNull($this->content($closed)['programado']);$this->assertSame([],$service->report($this->season,$this->other)['targets']);
        $this->expectException(\DomainException::class);$service->savePlan($this->admin,$this->season,$this->other,['2026-10-20'=>30,'2026-10-27'=>20],'Metas inválidas',0);
    }
    public function testFutureCloseInvalidPlanAndPermissionsAreBlocked(): void
    {
        $service=new CurvaSemanal();
        foreach([
            fn()=>$service->close($this->admin,$this->season,$this->area,'2026-11-03',now:new \DateTimeImmutable('2026-10-27T12:00:00-03:00')),
            fn()=>$service->close($this->admin,$this->season,$this->area,'2026-10-26'),
            fn()=>$service->savePlan($this->admin,$this->season,$this->area,['2026-10-27'=>101],'Inválido',0),
            fn()=>$service->savePlan($this->admin,$this->season,$this->area,['2026-10-28'=>30],'Inválido',0),
            fn()=>$service->savePlan($this->admin,$this->season,$this->area,[],'',0),
        ] as $operation) { try{$operation();$this->fail('Operação inválida aceita');}catch(\DomainException){$this->assertTrue(true);} }
        $this->expectException(\Cake\Http\Exception\ForbiddenException::class);$service->savePlan($this->pcm,$this->season,$this->area,[],'Sem permissão',0);
    }
    public function testOperatingDaysUseExistingCalendarExceptionsAndExposeDifferences(): void
    {
        $calendars=Access::table('CalendariosOperacionais');$calendar=$calendars->saveOrFail(Access::entity($calendars,['entressafra_id'=>$this->season,'chave'=>'area:'.$this->area,'area_fabrica_id'=>$this->area,'data_inicio'=>'2026-10-15','data_fim'=>'2026-10-30','inicio_confirmado'=>true]));
        $service=new CurvaSemanal();$this->assertSame(12,$service->operatingDays($this->season,$this->area,'2026-10-26')['realizados']);
        $service->saveOperatingDays($this->admin,$this->season,$this->area,[1,2,3,4,5],['2026-10-23'],'Regra operacional');
        $days=$service->operatingDays($this->season,$this->area,'2026-10-26');
        $this->assertSame(7,$days['realizados']);$this->assertSame(4,$days['restantes']);$this->assertCount(1,$days['warnings']);
        $this->assertSame('2026-10-15',$calendars->get($calendar->id)->data_inicio->format('Y-m-d'));
    }
    public function testTrendUsesLatestActualAndClampsWithoutChangingRealized(): void
    {
        $points=[['referencia'=>'2026-10-13','programado'=>30,'realizado'=>50,'tendencia'=>null],['referencia'=>'2026-10-20','programado'=>40,'realizado'=>80,'tendencia'=>null],['referencia'=>'2026-10-27','programado'=>50,'realizado'=>90,'tendencia'=>null],['referencia'=>'2026-11-03','programado'=>60,'realizado'=>null,'tendencia'=>null]];
        $trend=CurvaSemanal::trend($points);$this->assertSame([null,null,$points[2]['realizado'],100.],array_column($trend,'tendencia'));$this->assertNull($trend[3]['realizado']);
        $points[1]['realizado']=null;
        $this->assertSame([null,null,$points[2]['realizado'],100.], array_column(CurvaSemanal::trend($points),'tendencia'));
    }
    public function testLegacyWeightsAreIgnoredAndPlanningDoesNotModifyOperationalData(): void
    {
        (new \App\Service\Evolucao())->version($this->admin,$this->season,'pesos','Pesos legados',array_combine($this->orders,[100,1,1,1]),true);
        $db=Access::table('Atividades')->getConnection();$before=[];
        foreach(['atividades','apontamentos','insumos','evolucao_registros'] as $table)$before[$table]=$db->execute('SELECT * FROM '.$table.' ORDER BY id')->fetchAll('assoc');
        $service=new CurvaSemanal();$service->savePlan($this->admin,$this->season,$this->area,['2026-10-27'=>35],'Programação sem pesos',0);
        $id=$service->close($this->admin,$this->season,$this->area,'2026-10-27');$this->assertSame(62.5,$this->content($id)['realizado']);
        $this->assertNull((new \App\Service\Curva())->report($this->season,(string)$this->area)['official']);
        foreach($before as $table=>$rows)$this->assertSame($rows,$db->execute('SELECT * FROM '.$table.' ORDER BY id')->fetchAll('assoc'));
    }
    public function testCommandDryRunAndRepeatedExecutionAreIdempotent(): void
    {
        $command=new \App\Command\CurvaSemanalCommand();$io=$this->createMock(\Cake\Console\ConsoleIo::class);
        $options=['usuario'=>(string)$this->admin,'entressafra'=>(string)$this->season,'setor'=>(string)$this->area,'referencia'=>'2026-10-27','simular'=>true];
        $this->assertSame(0,$command->execute(new \Cake\Console\Arguments([],$options,[]),$io));
        $this->assertSame(0,Access::table('EvolucaoVersoes')->find()->where(['tipo'=>'curva_sem'])->count());
        $options['simular']=false;
        for($i=0;$i<2;$i++)$this->assertSame(0,$command->execute(new \Cake\Console\Arguments([],$options,[]),$io));
        $this->assertSame(1,Access::table('EvolucaoVersoes')->find()->where(['tipo'=>'curva_sem'])->count());
        $options['usuario']=(string)$this->pcm;$this->assertSame(1,$command->execute(new \Cake\Console\Arguments([],$options,[]),$io));
        PeriodoContexto::set($this->season);
    }
    public function testElectricalSimulationIsAdminOnlyReadOnlyAndReturnsToRealData(): void
    {
        $areas=Access::table('AreasFabrica');$row=$areas->get($this->area);$row->nome='ELÉTRICA';$areas->saveOrFail($row);
        $seasons=Access::table('Entressafras');$season=$seasons->get($this->season);$season->data_fim='2027-04-10';$seasons->saveOrFail($season);
        $this->autoCalendar($this->area,'2026-10-14','2027-04-10');
        (new CurvaSemanal())->close($this->admin,$this->season,$this->area,'2026-10-27',null,null,new \DateTimeImmutable('2026-10-27T12:00:00Z'));
        $db=$areas->getConnection();
        $state=static function()use($db):array{$out=[];foreach(['atividades','apontamentos','insumos','evolucao_registros','evolucao_versoes','calendarios_operacionais','auditorias'] as $table)$out[$table]=$db->execute('SELECT * FROM '.$table.' ORDER BY id')->fetchAll('assoc');return $out;};
        $before=$state();$url='/controle-pcm?exibicao=semanal&area_id='.$this->area;
        $extract=static function(string $html):array{$doc=new \DOMDocument();@$doc->loadHTML($html);$xp=new \DOMXPath($doc);return ['planned'=>$xp->query('//*[@data-series="programado"]')->item(0)->getAttribute('d'),'bar'=>$doc->saveHTML($xp->query('//*[@data-total]')->item(0)),'weeks'=>$xp->query('//*[@data-week]')->length,'realized'=>$xp->query('//*[@data-series="realizado"]')->item(0)->getAttribute('d')];};
        $this->get($url);$this->assertResponseOk();$real=$extract((string)$this->_response->getBody());$this->assertResponseContains('Simular evolução');
        $this->get($url.'&simular=eletrica');$this->assertResponseOk();$this->assertHeader('Cache-Control','no-store, private');
        $this->assertResponseContains('SIMULAÇÃO — DADOS FICTÍCIOS');$this->assertResponseContains('Realizado simulado');$this->assertResponseContains('Tendência simulada');$this->assertResponseContains('Voltar aos dados reais');
        $sim=$extract((string)$this->_response->getBody());
        foreach(['planned','bar','weeks'] as $key)$this->assertSame($real[$key],$sim[$key]);
        $this->assertNotSame($real['realized'],$sim['realized']);
        $this->assertSame($before,$state());
        if(getenv('CURVA_SEMANAL_PREVIEW'))file_put_contents(TMP.'curva-simulacao-preview.html',(string)$this->_response->getBody());
        $this->get($url);$this->assertResponseOk();$this->assertResponseNotContains('data-simulation="true"');$this->assertSame($real,$extract((string)$this->_response->getBody()));
        $this->get('/controle-pcm?area_id='.$this->other.'&simular=eletrica');$this->assertResponseCode(400);
        $this->get('/controle-pcm?area_id='.$this->other);$this->assertResponseOk();$this->assertResponseNotContains('data-simulation="true"');
        $this->auth($this->pcm);$this->get($url.'&simular=eletrica');$this->assertResponseCode(403);
        $this->get($url);$this->assertResponseOk();$this->assertResponseNotContains('Simular evolução');$this->assertResponseNotContains('data-simulation="true"');
        $this->assertSame($before,$state());
    }
    public function testAdminHttpPlanClosingHistoryAndPcmReadOnly(): void
    {
        $table=Access::table('CalendariosOperacionais');$table->saveOrFail(Access::entity($table,['entressafra_id'=>$this->season,'chave'=>'area:'.$this->area,'area_fabrica_id'=>$this->area,'data_inicio'=>'2026-10-14','data_fim'=>'2026-11-02','inicio_confirmado'=>true,'dias_semana'=>'[1,2,3,4,5,6,7]']));
        $url='/curva-s/programacao?area_id='.$this->area;$this->get($url);$this->assertResponseOk();$this->assertResponseContains('2026-10-20');
        $this->post($url,['acao'=>'metas','base'=>'0','metas'=>['2026-10-20'=>'5','2026-10-27'=>'35'],'motivo'=>'Plano HTTP']);$this->assertResponseOk();$this->assertSame(0,Access::table('EvolucaoVersoes')->find()->where(['tipo'=>'curva_meta'])->count());
        $this->post($url,['acao'=>'apurar','referencia'=>'2026-10-27']);$this->assertResponseCode(302);
        $this->get('/controle-pcm?exibicao=semanal&area_id='.$this->area);$this->assertResponseOk();$this->assertResponseContains('63%');$this->assertResponseContains('70%');$this->assertResponseContains('Atrasado');$this->assertResponseContains('data-series="tendencia"');$this->assertResponseNotContains('Pesos oficiais pendentes');
        $this->assertResponseContains('data-value="62.5"');$this->assertResponseContains('-7,00 p.p.');
        $this->assertDoesNotMatchRegularExpression('/\d+[,.]\d+%/',(string)$this->_response->getBody());
        $dom=new \DOMDocument();@$dom->loadHTML((string)$this->_response->getBody());$xp=new \DOMXPath($dom);
        $bar=$xp->query('//*[@data-total]')->item(0);$this->assertNotNull($bar);
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
        $position=\App\Service\ProgramacaoAutomatica::position((new CurvaSemanal())->automaticCalendar($this->season,$this->area),$today);
        $this->assertSame((string)$position['total'],$bar->getAttribute('data-total'));
        $this->assertSame((string)$position['decorridos'],$bar->getAttribute('data-elapsed'));
        $this->assertSame((string)$position['restantes'],$bar->getAttribute('data-remaining'));
        $this->assertSame(5,$xp->query('//*[contains(@class,"curve-history")]//th')->length);
        $this->assertResponseContains('realizado dinâmico');
        if(getenv('CURVA_SEMANAL_PREVIEW'))file_put_contents(TMP.'curva-semanal-preview.html',(string)$this->_response->getBody());
        $this->get($url);$this->assertResponseOk();$this->assertResponseContains('Histórico de versões');
        $this->auth($this->pcm);$this->get($url);$this->assertResponseCode(403);$this->get('/controle-pcm?area_id='.$this->area);$this->assertResponseOk();
    }
}
