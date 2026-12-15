<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Database\Driver\Postgres;

/** Vínculos operacionais atuais e composição física efetiva em cada data. */
final class ConsolidacaoMoenda
{
    private const DOCUMENTAIS = ['005781','005812','005903','005929','005950'];
    private const ALTERNATIVAS = ['005812'=>'006539','005950'=>'005952'];

    public static function fonte(): string
    {
        return "(SELECT origem.*, CASE WHEN m.peso>0 AND ref.dia<CAST(v.vigencia AS VARCHAR(10)) THEN m.caderno_anterior ELSE origem.caderno_id END AS livro_vigente,
            CASE WHEN m.peso>0 AND ref.dia<CAST(v.vigencia AS VARCHAR(10)) THEN m.area_anterior ELSE COALESCE(origem.area_curva_id,livro.area_curva_id) END AS area_vigente,
            CASE WHEN ref.dia>=CAST(v.vigencia AS VARCHAR(10)) THEN m.peso ELSE 1 END AS peso_vigente,
            CASE WHEN ref.dia>=CAST(v.vigencia AS VARCHAR(10)) THEN v.vigencia END AS inicio_bloco,
            CASE WHEN m.peso>0 THEN 1.0*m.soma/m.peso END AS saldo_bloco
            FROM atividades origem CROSS JOIN (SELECT CAST(? AS VARCHAR(10)) AS dia) ref
            LEFT JOIN cadernos livro ON livro.id=origem.caderno_id
            LEFT JOIN moenda_membros m ON m.atividade_id=origem.id
            LEFT JOIN moenda_consolidacoes v ON v.id=m.consolidacao_id
            WHERE m.atividade_id IS NULL OR ref.dia<CAST(v.vigencia AS VARCHAR(10)) OR m.peso>0) a";
    }

    /** Exclui da seleção de lançamento as O.S. ainda consultáveis no histórico. */
    public static function filtroLancamento(): string
    {
        return "NOT EXISTS (SELECT 1 FROM moenda_consolidacoes v
            LEFT JOIN moenda_membros m ON m.consolidacao_id=v.id AND m.atividade_id=Atividades.id
            WHERE v.entressafra_id=Atividades.entressafra_id AND COALESCE(m.peso,0)=0
            AND (m.atividade_id IS NOT NULL OR Atividades.caderno_id=v.caderno_id OR
            COALESCE(Atividades.area_curva_id,(SELECT area_curva_id FROM cadernos WHERE id=Atividades.caderno_id))=v.area_id))";
    }

    public static function exigirLancamento(int $season, int $id, string $reference): void
    {
        $db=Access::table('Atividades')->getConnection();
        $row=$db->execute('SELECT v.vigencia,m.peso,a.caderno_id,v.caderno_id AS destino,
            COALESCE(a.area_curva_id,c.area_curva_id) AS area,v.area_id
            FROM moenda_consolidacoes v JOIN atividades a ON a.entressafra_id=v.entressafra_id
            LEFT JOIN cadernos c ON c.id=a.caderno_id LEFT JOIN moenda_membros m ON m.atividade_id=a.id
            WHERE v.entressafra_id=? AND a.id=?',[$season,$id])->fetch('assoc');
        if (!$row) return;
        if (($row['peso']!==null || $row['caderno_id']==$row['destino'] || $row['area']==$row['area_id'])
            && ((int)$row['peso']===0 || $reference<$row['vigencia'])) {
            throw new \DomainException('A evolução da MOENDA está restrita às principais, a partir da vigência.');
        }
    }

    public static function ativar(int $actor,int $season,int $book,string $date,bool $usar6539,bool $usar5952): void
    {
        $user=Access::actor($actor);
        Access::admin($user);
        PeriodoContexto::writable($season);
        $db=Access::table('Atividades')->getConnection();
        $map=json_decode(file_get_contents(RESOURCES.'moenda-2026-2027.json'),true,512,JSON_THROW_ON_ERROR);
        $aliases=array_filter(self::ALTERNATIVAS,fn($num)=>$num==='006539'?$usar6539:$usar5952);
        $memory=json_encode(['caderno'=>'MOENDA 2026/2027','percentuais'=>$map,'correspondencias'=>$aliases],JSON_THROW_ON_ERROR);
        $db->transactional(function () use ($db,$season,$book,$date,$user,$map,$aliases,$memory) {
            $lock=$db->getDriver() instanceof Postgres?' FOR UPDATE':'';
            $period=$db->execute('SELECT data_inicio,data_fim FROM entressafras WHERE id=?'.$lock,[$season])->fetch('assoc');
            $prior=$db->execute('SELECT * FROM moenda_consolidacoes WHERE entressafra_id=?',[$season])->fetch('assoc');
            if ($prior) {
                if ($prior['vigencia']===$date && (int)$prior['caderno_id']===$book && $prior['memoria']===$memory) return;
                throw new \DomainException('Já existe uma consolidação com outra composição ou vigência.');
            }
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
            if (!$period || $date!==$today || $date<$period['data_inicio'] || $date>$period['data_fim']) {
                throw new \DomainException('Ative no dia do corte aprovado, dentro da entressafra.');
            }
            $target=$db->execute('SELECT c.area_curva_id FROM cadernos c JOIN areas_fabrica ar ON ar.id=c.area_curva_id
                WHERE c.id=? AND c.entressafra_id=? AND UPPER(TRIM(c.nome))=\'MOENDA\' AND UPPER(TRIM(ar.nome))=\'MOENDA\'',[$book,$season])->fetch('assoc');
            if (!$target) throw new \DomainException('Destino deve ser o caderno MOENDA com área principal MOENDA.');
            $rows=$db->execute("SELECT a.*,COALESCE(a.area_curva_id,c.area_curva_id) AS area_anterior FROM atividades a
                LEFT JOIN cadernos c ON c.id=a.caderno_id WHERE a.entressafra_id=? AND a.os_filial='01'".
                ($lock?' FOR UPDATE OF a':''),[$season])->fetchAll('assoc');
            $orders=array_column($rows,null,'os_numero');
            $db->insert('moenda_consolidacoes',['entressafra_id'=>$season,'caderno_id'=>$book,'area_id'=>$target['area_curva_id'],
                'vigencia'=>$date,'usuario_id'=>$user->id,'created'=>gmdate('Y-m-d H:i:s'),'memoria'=>$memory]);
            $version=$db->execute('SELECT id FROM moenda_consolidacoes WHERE entressafra_id=?',[$season])->fetch('assoc')['id'];
            foreach ($map as $principal=>$physical) {
                if (!isset($orders[$principal])) throw new \DomainException("Principal ausente: $principal");
                foreach ($physical as $numero=>$percentual) {
                    $keys=[$numero];
                    if (isset($aliases[$numero])) $keys[]=$aliases[$numero];
                    foreach ($keys as $key) {
                        $order=$orders[$key]??null;
                        if (!$order && in_array($key,self::DOCUMENTAIS,true)) continue;
                        if (!$order || $order['tipo_planejamento']!==Planejamento::PROGRAMADA) throw new \DomainException("O.S. ausente ou fora do planejamento: $key");
                        $main=$key===$principal;
                        $db->insert('moenda_membros',['consolidacao_id'=>$version,'atividade_id'=>$order['id'],'principal_id'=>$orders[$principal]['id'],
                            'caderno_anterior'=>$order['caderno_id'],'area_anterior'=>$order['area_anterior'],
                            'peso'=>$main?count($physical):0,'soma'=>$main?array_sum($physical):0]);
                        if ($main) {
                            $db->update('atividades',['caderno_id'=>$book,'area_curva_id'=>null,'modified'=>gmdate('Y-m-d H:i:s')],['id'=>$order['id']]);
                            Access::audit($user,'moenda_principal_vigencia',null,['caderno_id'=>$order['caderno_id'],'area_curva_id'=>$order['area_curva_id']],
                                ['atividade_id'=>$order['id'],'caderno_id'=>$book,'consolidacao_id'=>$version,'vigencia'=>$date],null);
                        }
                    }
                }
            }
            if ($db->execute('SELECT 1 FROM moenda_membros m JOIN evolucao_registros r ON r.atividade_id=m.atividade_id
                JOIN evolucao_semanas w ON w.id=r.semana_id WHERE m.consolidacao_id=? AND w.referencia>=? LIMIT 1',[$version,$date])->fetch()) {
                throw new \DomainException('Já existem lançamentos na vigência. Concilie o corte antes da ativação.');
            }
        });
    }
}
