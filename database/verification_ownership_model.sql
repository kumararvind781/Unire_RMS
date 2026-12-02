-- UNIRE RMS ownership model verification queries (read-only)

-- A) Processes assigned to more than one TL (this is allowed by the new model).
SELECT p.process_name, p.process_code,
       COUNT(DISTINCT m.tl_id) AS assigned_tl_count,
       GROUP_CONCAT(DISTINCT t.tl_name ORDER BY t.tl_name SEPARATOR ', ') AS assigned_tls
FROM process_master p
JOIN tl_process_mapping m ON m.process_id=p.id
JOIN tl_master t ON t.id=m.tl_id AND t.is_active=1
WHERE p.is_active=1
GROUP BY p.id,p.process_name,p.process_code
HAVING COUNT(DISTINCT m.tl_id)>1
ORDER BY p.process_name;

-- B) Manager + Process actual resource counts. Every employee ID is counted once.
SELECT u.name AS manager_name,p.process_name,p.process_code,
       COUNT(DISTINCT e.id) AS total_resources,
       COUNT(DISTINCT CASE WHEN e.status='Working' AND COALESCE(e.billing_type,'Billable')='Billable' THEN e.id END) AS billable,
       COUNT(DISTINCT CASE WHEN COALESCE(e.billing_type,'')='Non-Billable' OR e.status IN ('Bench','Training') THEN e.id END) AS non_billable,
       COUNT(DISTINCT CASE WHEN COALESCE(e.billing_type,'')='Management Resource' THEN e.id END) AS management_resource
FROM employees e
JOIN users u ON u.id=e.manager_id
JOIN process_master p
  ON ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
      OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(p.process_name))))
WHERE e.status NOT IN ('Left','Resigned','Absconding')
  AND COALESCE(e.exit_case,'Active')='Active'
  AND p.is_active=1
GROUP BY u.id,u.name,p.id,p.process_name,p.process_code
ORDER BY u.name,p.process_name;

-- C) TL resource employee rows: these should be assigned to their own separate Process
-- (for example Process K), not mixed into the TL's operational Processes A/B/C.
SELECT e.id,e.emp_code,e.name,u.name AS manager_name,e.process_name,e.process_code,
       t.tl_name AS matched_tl
FROM employees e
JOIN tl_master t ON LOWER(TRIM(t.tl_name))=LOWER(TRIM(e.name)) AND t.is_active=1
LEFT JOIN users u ON u.id=e.manager_id
ORDER BY u.name,e.process_name,e.name;

-- D) Employee ownership conflicts: direct Manager reporting (blank TL) is allowed.
SELECT e.emp_code,e.name,u.name AS employee_manager,e.tl_name,e.process_name,e.process_code,
       tm.tl_name AS master_tl,tm_manager.name AS tl_reporting_manager,
       CASE
         WHEN COALESCE(e.tl_name,'')='' THEN 'Direct Manager report'
         WHEN tm.id IS NULL THEN 'TL missing from TL Master'
         WHEN tm.manager_id<>e.manager_id THEN 'Manager differs from TL owner'
         WHEN NOT EXISTS (
             SELECT 1 FROM process_master p
             JOIN tl_process_mapping m ON m.process_id=p.id
             WHERE m.tl_id=tm.id
               AND ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
                    OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(p.process_name))))
         ) THEN 'TL + Process mapping missing'
         ELSE 'OK'
       END AS audit_result
FROM employees e
LEFT JOIN users u ON u.id=e.manager_id
LEFT JOIN tl_master tm ON LOWER(TRIM(tm.tl_name))=LOWER(TRIM(e.tl_name))
LEFT JOIN users tm_manager ON tm_manager.id=tm.manager_id
WHERE e.status NOT IN ('Left','Resigned','Absconding')
  AND COALESCE(e.exit_case,'Active')='Active'
ORDER BY audit_result,u.name,e.process_name,e.name;
