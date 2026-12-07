<?php
declare(strict_types=1);

/** Index and shared cache operations used by the forum home and page footer. */
interface BoardIndexRepository {
    public function forumInfo(int $forumId): ?array;
    public function build(): array;
    public function invalidate(): void;
    public function cached(): array;
    public function latestTiming(): array;
}

/** PDO implementation shared by MySQL, MariaDB and PostgreSQL. */
final class PdoBoardIndexRepository implements BoardIndexRepository {
    public function __construct(private PDO $db) {}

    public function forumInfo(int $forumId): ?array {
        return one($this->db,
            'SELECT f.*,c.title category FROM rb_forums f JOIN rb_categories c ON c.id=f.category_id WHERE f.id=?',
            [$forumId]
        );
    }

    public function build(): array {
        $categories=sql($this->db,'SELECT id,title FROM rb_categories ORDER BY position,id')->fetchAll();
        $forums=sql($this->db,"SELECT f.id,f.category_id,f.title,f.description,
            COALESCE(a.topic_count,0) topic_count, COALESCE(a.post_count,0) post_count, COALESCE(a.last_id,0) last_id
            FROM rb_forums f
            LEFT JOIN (
              SELECT t.forum_id,COUNT(*) topic_count,SUM(s.n) post_count,MAX(s.last_id) last_id
              FROM rb_topics t
              JOIN (SELECT topic_id,COUNT(*) n,MAX(id) last_id FROM rb_posts GROUP BY topic_id) s ON s.topic_id=t.id
              GROUP BY t.forum_id
            ) a ON a.forum_id=f.id ORDER BY f.position,f.id")->fetchAll();
        return compact('categories','forums');
    }

    public function invalidate(): void {
        sql($this->db,"DELETE FROM rb_v3_meta WHERE kind='board_index_v1' AND owner_id=0");
    }

    public function cached(): array {
        $select="SELECT payload FROM rb_v3_meta WHERE kind='board_index_v1' AND owner_id=0";
        $unpack=static function(?array $row): ?array {
            $entry=$row?json_decode($row['payload'],true):null;
            if(($entry['expires']??0)<=time()||!isset($entry['index']['cache_build_ms']))return null;
            return $entry['index']+['cache_expires'=>$entry['expires']];
        };
        $index=$unpack(one($this->db,$select));
        if($index!==null)return $index+['index_cache'=>'hit'];

        $this->db->beginTransaction();
        try {
            // The builder and writers lock the same slot. A committed edit cannot leave an older snapshot behind.
            sql($this->db,"INSERT INTO rb_v3_meta(kind,owner_id,payload) VALUES('board_index_v1',0,'{}')"
                . skipDuplicate($this->db,'kind,owner_id','owner_id'));
            $index=$unpack(one($this->db,$select.' FOR UPDATE'));
            $state='hit';
            if($index===null){
                $started=hrtime(true);
                $index=$this->build();
                $index['cache_build_ms']=(hrtime(true)-$started)/1e6;
                $expires=time()+60;
                $json=json_encode(['expires'=>$expires,'index'=>$index],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                $index['cache_expires']=$expires;
                $state='bypass';
                if(strlen($json)<=1048576){
                    sql($this->db,"UPDATE rb_v3_meta SET payload=? WHERE kind='board_index_v1' AND owner_id=0",[$json]);
                    $state='filled';
                }
                metadataRepository($this->db)->save('board_cache_timing',0,[
                    'cache_build_ms'=>$index['cache_build_ms'],'expires'=>$expires,'stored'=>$state==='filled'
                ]);
            }
            $this->db->commit();
            return $index+['index_cache'=>$state];
        }catch(Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $e;
        }
    }

    public function latestTiming(): array {
        $row=one($this->db,"SELECT m.payload,c.owner_id AS cache_slot FROM rb_v3_meta m
            LEFT JOIN rb_v3_meta c ON c.kind='board_index_v1' AND c.owner_id=m.owner_id
            WHERE m.kind='board_cache_timing' AND m.owner_id=0");
        if($row){
            $timing=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
            $state='bypass';
            if($timing['stored'])$state=$row['cache_slot']!==null&&$timing['expires']>time()?'available':'stale';
            return ['cache_build_ms'=>$timing['cache_build_ms'],'index_cache'=>$state];
        }
        // First page visit, or an upgrade with an index built by the previous version.
        $index=$this->cached();
        $stored=$index['index_cache']!=='bypass';
        if($index['index_cache']==='hit'){
            $timing=['cache_build_ms'=>$index['cache_build_ms'],'expires'=>$index['cache_expires'],'stored'=>true];
            sql($this->db,"INSERT INTO rb_v3_meta(kind,owner_id,payload) VALUES('board_cache_timing',0,?)"
                . skipDuplicate($this->db,'kind,owner_id','owner_id'),
                [json_encode($timing,JSON_THROW_ON_ERROR)]
            );
        }
        return ['cache_build_ms'=>$index['cache_build_ms'],'index_cache'=>$stored?'available':'bypass'];
    }
}
