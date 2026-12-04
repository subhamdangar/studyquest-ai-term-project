<?php
/** Deterministic recommendation heuristic; never a second mastery posterior. */
namespace local_studyquestai\local;
final class recommendation_math {
    public const VERSION='mastery_uncertainty_recommendation_v1';
    public const DEFAULTS=['learning_area_weight'=>0.4,'question_type_weight'=>0.3,'joint_weight'=>0.3,
        'reliability_k'=>5.0,'exploitation_weight'=>0.7,'exploration_uncertainty_weight'=>0.75,
        'exploration_type_weakness_weight'=>0.25,'exploration_safeguard_enabled'=>true];
    public static function config(array $overrides=[]): array {
        if (array_diff_key($overrides,self::DEFAULTS)) { throw new \InvalidArgumentException('Unknown recommendation configuration'); }
        $c=array_replace(self::DEFAULTS,$overrides);
        foreach ($c as $key=>$v) {
            if ($key==='exploration_safeguard_enabled') {
                if (!is_bool($v)) { throw new \InvalidArgumentException('Safeguard must be boolean'); }
            } elseif ((!is_int($v) && !is_float($v)) || !is_finite((float)$v) || $v<0 || ($key!=='reliability_k' && $v>1)) {
                throw new \InvalidArgumentException('Invalid parameter: '.$key);
            }
        }
        if ($c['reliability_k']<=0 || abs($c['learning_area_weight']+$c['question_type_weight']+$c['joint_weight']-1)>1e-12
            || $c['learning_area_weight']+$c['joint_weight']<=0
            || abs($c['exploration_uncertainty_weight']+$c['exploration_type_weakness_weight']-1)>1e-12) {
            throw new \InvalidArgumentException('Weights must sum to one; local weight and k must be positive');
        }
        return $c;
    }
    public static function reliability(int $n,float $k=5): float {
        if ($n<0 || !is_finite($k) || $k<=0) { throw new \InvalidArgumentException('Invalid reliability input'); }
        return $n/($n+$k);
    }
    /** Validate the inherited Beta(1+c,1+w) contract, including unknown/null semantics. */
    public static function posterior(?array $p): array {
        if ($p===null) { return mastery_math::posterior(0,0); }
        foreach (['observations','alpha','beta','variance'] as $key) {
            if (!isset($p[$key]) || !is_numeric($p[$key]) || !is_finite((float)$p[$key])) { throw new \InvalidArgumentException('Invalid posterior '.$key); }
        }
        $n=$p['observations'];$a=$p['alpha'];$b=$p['beta'];
        if ($n<0 || $n>20000000 || $a>10000001 || $b>10000001 || floor($n)!=(float)$n || $a<1 || $b<1 || floor($a)!=(float)$a || floor($b)!=(float)$b || $a+$b!=$n+2
            || !array_key_exists('mastery',$p)) { throw new \InvalidArgumentException('Incompatible Beta-Bernoulli posterior'); }
        $v=$a*$b/(($a+$b)**2*($a+$b+1));
        if (abs($p['variance']-$v)>1e-12*max($v,1e-15) || ($n==0 && $p['mastery']!==null)
            || ($n>0 && (!is_numeric($p['mastery']) || !is_finite((float)$p['mastery']) || abs($p['mastery']-$a/($a+$b))>1e-12))) {
            throw new \InvalidArgumentException('Inconsistent posterior mean/variance');
        }
        return $p;
    }
    public static function difficulty(?float $local): array {
        if ($local!==null && (!is_finite($local) || $local<0 || $local>1)) { throw new \InvalidArgumentException('Invalid local mastery'); }
        $preferred=$local===null ? 2.0 : 1+2*$local;$ranking=[];
        foreach (mastery_engine::DIFFICULTIES as $i=>$label) { $ranking[]=['label'=>$label,'value'=>$i+1,'suitability'=>1-abs($i+1-$preferred)/2]; }
        usort($ranking,static fn($a,$b)=>($b['suitability']<=>$a['suitability']) ?: ($a['value']<=>$b['value']));
        return ['local_mastery_for_difficulty'=>$local,'preferred_difficulty'=>$preferred,'nearest_difficulty'=>$ranking[0]['label'],
            'difficulty_ranking'=>$ranking,'neutral_difficulty_fallback'=>$local===null];
    }
    public static function score(?array $area,?array $type,?array $joint,array $config=[]): array {
        $c=self::config($config);$ps=['area'=>self::posterior($area),'type'=>self::posterior($type),'joint'=>self::posterior($joint)];
        $weights=['area'=>$c['learning_area_weight'],'type'=>$c['question_type_weight'],'joint'=>$c['joint_weight']];
        $components=[];$den=0.0;$num=0.0;$localden=0.0;$localnum=0.0;
        foreach ($ps as $key=>$p) {
            $r=self::reliability((int)$p['observations'],$c['reliability_k']);$w=$weights[$key]*$r;
            $deficit=$p['mastery']===null ? null : 1-$p['mastery'];
            $components[$key]=['mastery'=>$p['mastery'],'observations'=>(int)$p['observations'],'alpha'=>$p['alpha'],'beta'=>$p['beta'],
                'ci_lower'=>$p['ci_lower']??null,'ci_upper'=>$p['ci_upper']??null,'evidence_status'=>$p['evidence_status']??null,
                'reliability'=>$r,'deficit'=>$deficit,'weighted_reliability'=>$w,'weighted_deficit'=>$deficit===null?0:$w*$deficit,
                'contributing_topics'=>$p['contributing_topics']??0,'contributing_subtopics'=>$p['contributing_subtopics']??0];
            $den+=$w;$num+=$components[$key]['weighted_deficit'];
            if ($key!=='type' && $p['mastery']!==null) { $localden+=$w;$localnum+=$w*$p['mastery']; }
        }
        foreach ($components as &$v) { $v['effective_weight']=$den>0?$v['weighted_reliability']/$den:0.0; }unset($v);
        $combined=$den>0?$num/$den:null;
        $r=$ps['joint']['observations']>0 && $combined!==null ? $components['joint']['reliability']*$combined : 0.0;
        $u=sqrt(12*$ps['joint']['variance']);
        if ($u>1+1e-12 || $u<0) { throw new \InvalidArgumentException('Invalid normalized uncertainty'); }$u=min(1.0,$u);
        $t=$components['type']['reliability']*($components['type']['deficit']??0);
        $e=$u*($c['exploration_uncertainty_weight']+$c['exploration_type_weakness_weight']*$t);
        foreach ([$r,$u,$t,$e] as $value) { if (!is_finite($value) || $value<0) { throw new \InvalidArgumentException('Nonfinite recommendation score'); } }
        return ['components'=>$components,'combined_deficit'=>$combined,'exploitation_score'=>$r,'normalized_uncertainty'=>$u,
            'historical_type_weakness'=>$t,'exploration_score'=>$e,'base_priority'=>$c['exploitation_weight']*$r+(1-$c['exploitation_weight'])*$e,
            'joint_observations'=>(int)$ps['joint']['observations']] + self::difficulty($localden>0?$localnum/$localden:null);
    }
}
