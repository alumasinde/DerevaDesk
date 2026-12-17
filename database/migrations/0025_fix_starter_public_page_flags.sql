-- 0025_fix_starter_public_page_flags.sql
-- On a fresh install the seed ran after 0021, so 0021's "Starter has no apply-and-pay
-- and no trust sections" update found no plans, and the seed then inserted Starter with
-- both flags at the column default (on). The seed now lists the flags; this puts Starter
-- right on databases set up that way. A Starter plan that platform staff have edited
-- (an 'update' on the plan in the audit log) is left as they set it.
UPDATE plans p
   SET p.has_apply_pay = 0, p.has_trust_sections = 0
 WHERE p.code = 'starter'
   AND NOT EXISTS (
       SELECT 1 FROM audit_log a
         JOIN audit_actions aa ON aa.id = a.audit_action_id
        WHERE a.subject_type = 'plan' AND a.subject_id = p.id AND aa.code = 'update'
   );
