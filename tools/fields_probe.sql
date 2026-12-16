-- Impact360 - READ-ONLY schema probe, SQL version (no file to deploy).
-- Run each statement in any MySQL/MariaDB client on the GLPI database. Nothing here writes.
-- Send back the output of steps 1, 2, 3 and 5 (and 4 for Longview). Values in step 4 are business data.

-- 1. Fields containers attached to Appliance, with the data table they should use
--    (Fields: glpi_plugin_fields_ + itemtype lower + container name minus a trailing "s" + "s").
SELECT c.id, c.name, c.label, c.type AS container_type, c.is_active, c.itemtypes,
       CONCAT('glpi_plugin_fields_appliance', REGEXP_REPLACE(LOWER(c.name), 's$', ''), 's') AS data_table
FROM glpi_plugin_fields_containers c
WHERE c.itemtypes LIKE '%Appliance%';

-- 2. Every field of those containers, with the physical column it resolves to.
SELECT c.name AS container, f.ranking, f.label, f.name AS field_name, f.type, f.multiple, f.is_active, f.is_readonly,
       CASE
         WHEN f.type = 'header'            THEN NULL
         WHEN f.type = 'dropdown'          THEN CONCAT('plugin_fields_', f.name, 'dropdowns_id')
         WHEN f.type = 'glpi_item'         THEN CONCAT('itemtype_', f.name, ' + items_id_', f.name)
         ELSE f.name
       END AS column_name,
       CASE
         WHEN f.type = 'dropdown'          THEN CONCAT('glpi_plugin_fields_', f.name, 'dropdowns')
         WHEN f.type LIKE 'dropdown-%'     THEN SUBSTRING(f.type, 10)
         ELSE NULL
       END AS value_table_or_itemtype
FROM glpi_plugin_fields_fields f
JOIN glpi_plugin_fields_containers c ON c.id = f.plugin_fields_containers_id
WHERE c.itemtypes LIKE '%Appliance%'
ORDER BY c.id, f.ranking;

-- 3. The real columns of the data table (replace the name with data_table from step 1).
SHOW COLUMNS FROM glpi_plugin_fields_appliancetcservices;

-- 4. Longview's rows (appliance 27): its Fields row, then its webapplications row if that plugin is installed.
--    Replace the Fields table name as in step 3.
SELECT * FROM glpi_plugin_fields_appliancetcservices WHERE itemtype = 'Appliance' AND items_id = 27;
SELECT * FROM glpi_plugin_webapplications_appliances WHERE appliances_id = 27;

-- 5. Columns of the two non-Fields tables the rules may read (empty result = table does not exist).
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('glpi_plugin_webapplications_appliances', 'glpi_appliances_items_relations')
ORDER BY TABLE_NAME, ORDINAL_POSITION;
