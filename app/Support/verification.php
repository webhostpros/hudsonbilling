<?php
declare(strict_types=1);

// Enqueue in the same transaction as the verification. A customer has two signup notices.
function hudson_verification_enqueue(int $userId, string $step): void
{
    if (!in_array($step, ['email', 'text'], true)) throw new InvalidArgumentException('Unknown verification step.');
    hudson_database()->prepare('INSERT IGNORE INTO signup_verification_notices(user_id,step) VALUES(?,?)')->execute([$userId,$step]);
}

function hudson_verification_dispatch(?int $userId=null): void
{
    $db=hudson_database();
    try {
        $q=$db->prepare('SELECT user_id,step FROM signup_verification_notices WHERE sent_at IS NULL'.($userId===null?'':' AND user_id=?').' ORDER BY created_at,step LIMIT 100');
        $q->execute($userId===null?[]:[$userId]);
        foreach($q->fetchAll() as $notice){
            $id=(int)$notice['user_id'];$step=(string)$notice['step'];$lock='hb-signup-notice-'.$id.'-'.$step;
            $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if(!(int)$q->fetchColumn())continue;
            try {
                $q=$db->prepare('SELECT sent_at FROM signup_verification_notices WHERE user_id=? AND step=?');$q->execute([$id,$step]);if($q->fetchColumn())continue;
                $q=$db->prepare('SELECT * FROM users WHERE id=?');$q->execute([$id]);$user=$q->fetch();if(!$user)continue;
                $emailVerified=hudson_email_is_verified($user);$textVerified=hudson_phone_is_verified($user);
                $q=$db->prepare("SELECT sp.name,so.status FROM service_orders so JOIN service_plans sp ON sp.id=so.service_plan_id JOIN orders o ON o.id=so.order_id WHERE so.user_id=? AND o.removed_at IS NULL AND o.status NOT IN('cancelled','refunded') ORDER BY so.id");$q->execute([$id]);$services=$q->fetchAll();
                $parts=['Customer #'.$id.': '.trim($user['first_name'].' '.$user['last_name']).' ('.$user['email'].')','Email: '.($emailVerified?'verified':'verification required'),'Text: '.($textVerified?'verified':'verification required'),'Account status: '.$user['status']];
                foreach($services as $service)$parts[]=$service['name'].': '.str_replace('_',' ',$service['status']);
                if(!$services)$parts[]='No plan ordered yet.';
                if($step==='email')$parts[]='Next: complete checkout and any remaining verification in the account area.';
                else $parts[]='Both verification steps are complete. The customer and all new orders are ready for approval. Review payment and approve activation in Orders.';
                $sent=hudson_domain_notify_admin('signup_'.$step.'_verified','Customer '.$step.' verified: #'.$id,implode(' | ',$parts),null,$id,hudson_site_url(hudson_admin_url(['view'=>'client','id'=>$id])));
                $db->prepare('UPDATE signup_verification_notices SET attempts=attempts+1,last_attempt_at=NOW(),sent_at=IF(?,NOW(),sent_at) WHERE user_id=? AND step=?')->execute([$sent?1:0,$id,$step]);
            } finally {$db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
        }
    } catch(Throwable $e) {error_log('HudsonBilling signup notification dispatch needs retry.');}
}
