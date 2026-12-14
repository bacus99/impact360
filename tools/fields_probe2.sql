-- Impact360 - READ-ONLY probe, round 2 (exact names from fields_probe.sql steps 1-3). Nothing here writes.
-- Paste back the output of A, B, C, D (and E if you ran step 4/5 of fields_probe.sql).

-- A. How many appliances have a TC Services row at all, and how many appliances exist.
SELECT (SELECT COUNT(*) FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24) AS tcservice_rows,
       (SELECT COUNT(*) FROM glpi_appliances WHERE is_deleted = 0) AS appliances;

-- B. Which column really holds the data: filled counts per column, dropdown "plugin_fields_..._id" column vs
--    its legacy plain twin, plus the two orphan columns that belong to no field.
SELECT 'plugin_fields_tierlevelfielddropdowns_id' AS col, SUM(plugin_fields_tierlevelfielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_criticalitytierfielddropdowns_id' AS col, SUM(plugin_fields_criticalitytierfielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_recoverytimeobjectivefielddropdowns_id' AS col, SUM(plugin_fields_recoverytimeobjectivefielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_recoverypointobjectivefielddropdowns_id' AS col, SUM(plugin_fields_recoverypointobjectivefielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_blackteststatusfielddropdowns_id' AS col, SUM(plugin_fields_blackteststatusfielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_drsolutiontypefielddropdowns_id' AS col, SUM(plugin_fields_drsolutiontypefielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_drtesttypefielddropdowns_id' AS col, SUM(plugin_fields_drtesttypefielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_businessriskfielddropdowns_id' AS col, SUM(plugin_fields_businessriskfielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_businesspriorityfielddropdowns_id' AS col, SUM(plugin_fields_businesspriorityfielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_supportperiodfielddropdowns_id' AS col, SUM(plugin_fields_supportperiodfielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_costsredistributiontcofielddropdowns_id' AS col, SUM(plugin_fields_costsredistributiontcofielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'plugin_fields_tcofielddropdowns_id (orphan)' AS col, SUM(plugin_fields_tcofielddropdowns_id > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'tierlevelfield (legacy twin)' AS col, SUM(tierlevelfield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'recoverytimeobjectivefield (legacy twin)' AS col, SUM(recoverytimeobjectivefield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'recoverypointobjectivefield (legacy twin)' AS col, SUM(recoverypointobjectivefield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'drtesttypefield (legacy twin)' AS col, SUM(drtesttypefield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'businessriskfield (legacy twin)' AS col, SUM(businessriskfield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'businesspriorityfield (legacy twin)' AS col, SUM(businesspriorityfield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'supportperiodfield (legacy twin)' AS col, SUM(supportperiodfield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'costsredistributiontcofield (legacy twin)' AS col, SUM(costsredistributiontcofield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'users_id_ownermanagementfield' AS col, SUM(users_id_ownermanagementfield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'users_id_blacktestedbyfield' AS col, SUM(users_id_blacktestedbyfield > 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'lastdrtestfield' AS col, SUM(COALESCE(lastdrtestfield,'') <> '') AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'lastdisasterrecoverytestedfield' AS col, SUM(COALESCE(lastdisasterrecoverytestedfield,'') <> '') AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'nextdisasterrecoveryplanningfield' AS col, SUM(COALESCE(nextdisasterrecoveryplanningfield,'') <> '') AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'blacktesteddatefield' AS col, SUM(COALESCE(blacktesteddatefield,'') <> '') AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'drdocumentationurlfield' AS col, SUM(COALESCE(drdocumentationurlfield,'') <> '') AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isdisasterrecoveryfield = 1' AS col, SUM(isdisasterrecoveryfield = 1) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isdisasterrecoveryfield = 0' AS col, SUM(isdisasterrecoveryfield = 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isdisasterrecoveryfield IS NULL' AS col, SUM(isdisasterrecoveryfield IS NULL) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isdisasterrecoverydocumentedfield = 1' AS col, SUM(isdisasterrecoverydocumentedfield = 1) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isdisasterrecoverydocumentedfield = 0' AS col, SUM(isdisasterrecoverydocumentedfield = 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isdisasterrecoverydocumentedfield IS NULL' AS col, SUM(isdisasterrecoverydocumentedfield IS NULL) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isblackfieldtwo = 1' AS col, SUM(isblackfieldtwo = 1) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isblackfieldtwo = 0' AS col, SUM(isblackfieldtwo = 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'isblackfieldtwo IS NULL' AS col, SUM(isblackfieldtwo IS NULL) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'blacktestedfield = 1' AS col, SUM(blacktestedfield = 1) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'blacktestedfield = 0' AS col, SUM(blacktestedfield = 0) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
UNION ALL
SELECT 'blacktestedfield IS NULL' AS col, SUM(blacktestedfield IS NULL) AS filled FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24
;

-- C. The values of every dropdown that feeds a rule (small tables; * because the column set is not verified).
--    Tell me which of "Tier Levels" / "Criticality Tiers" is the Tier 1-4 one by pasting both.
SELECT 'tierlevel' AS dd, d.* FROM glpi_plugin_fields_tierlevelfielddropdowns d LIMIT 60;
SELECT 'criticalitytier' AS dd, d.* FROM glpi_plugin_fields_criticalitytierfielddropdowns d LIMIT 60;
SELECT 'rto' AS dd, d.* FROM glpi_plugin_fields_recoverytimeobjectivefielddropdowns d LIMIT 60;
SELECT 'rpo' AS dd, d.* FROM glpi_plugin_fields_recoverypointobjectivefielddropdowns d LIMIT 60;
SELECT 'blackteststatus' AS dd, d.* FROM glpi_plugin_fields_blackteststatusfielddropdowns d LIMIT 60;
SELECT 'drsolutiontype' AS dd, d.* FROM glpi_plugin_fields_drsolutiontypefielddropdowns d LIMIT 60;

-- D. Date columns are varchar(255): what is actually stored? (format class, count, one example)
SELECT 'lastdisasterrecoverytestedfield' AS col, CASE WHEN lastdisasterrecoverytestedfield IS NULL OR lastdisasterrecoverytestedfield = '' THEN 'empty' WHEN lastdisasterrecoverytestedfield REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN 'YYYY-MM-DD' ELSE 'OTHER' END AS format, COUNT(*) AS n, MIN(lastdisasterrecoverytestedfield) AS example FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24 GROUP BY 2
UNION ALL
SELECT 'nextdisasterrecoveryplanningfield' AS col, CASE WHEN nextdisasterrecoveryplanningfield IS NULL OR nextdisasterrecoveryplanningfield = '' THEN 'empty' WHEN nextdisasterrecoveryplanningfield REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN 'YYYY-MM-DD' ELSE 'OTHER' END AS format, COUNT(*) AS n, MIN(nextdisasterrecoveryplanningfield) AS example FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24 GROUP BY 2
UNION ALL
SELECT 'blacktesteddatefield' AS col, CASE WHEN blacktesteddatefield IS NULL OR blacktesteddatefield = '' THEN 'empty' WHEN blacktesteddatefield REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN 'YYYY-MM-DD' ELSE 'OTHER' END AS format, COUNT(*) AS n, MIN(blacktesteddatefield) AS example FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24 GROUP BY 2
UNION ALL
SELECT 'lastdrtestfield' AS col, CASE WHEN lastdrtestfield IS NULL OR lastdrtestfield = '' THEN 'empty' WHEN lastdrtestfield REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN 'YYYY-MM-DD' ELSE 'OTHER' END AS format, COUNT(*) AS n, MIN(lastdrtestfield) AS example FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND plugin_fields_containers_id = 24 GROUP BY 2
;

-- E. Longview (appliance 27): its TC Services row, with the dropdown ids still to be resolved via C.
SELECT * FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND items_id = 27 AND plugin_fields_containers_id = 24;
