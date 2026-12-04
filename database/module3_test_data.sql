-- Module 3 test data: the starting stock that each SQAP / SQAD test case expects.
-- The shared seed data (iptb_lsms.sql) has 0 stock at Kuantan, so set the stock before each test.
--
-- How to use: phpMyAdmin > select iptb_lsms > SQL. Paste ONLY the block of the test you are about to run, then Go.
-- Test setup only. On real data, stock is changed only by deliveries, sales and adjustments (the triggers).
-- PHG = Kuantan, KTN = Kota Bharu. Prices from the product list: LUB-005 RM 6.50, LUB-006 RM 7.50.


-- SQAD FS-1, then FS-2 (and SQAP QAS1-01): Kuantan, LUB-005 = 25 and LUB-006 = 12.
-- FS-1: sell 5 x LUB-005 + 2 x LUB-006 -> 20 and 10, "Stock: LUB-005 -5, LUB-006 -2", invoice RM 47.50.
-- FS-2: edit that sale's LUB-005 line from 5 to 3 -> 22, "LUB-005 +2".
UPDATE location_stock s JOIN locations l USING (location_id) JOIN products p USING (product_id)
   SET s.current_stock = CASE p.sku WHEN 'LUB-005' THEN 25 ELSE 12 END
 WHERE l.location_code = 'PHG' AND p.sku IN ('LUB-005', 'LUB-006');


-- SQAP Table 3 (TC3-01 to TC3-05): Kota Bharu, LUB-005 = 24.
UPDATE location_stock s JOIN locations l USING (location_id) JOIN products p USING (product_id)
   SET s.current_stock = 24
 WHERE l.location_code = 'KTN' AND p.sku = 'LUB-005';


-- SQAP QAS1-03: Kota Bharu, LUB-007 = 10 (write off 2 expired -> 8).
UPDATE location_stock s JOIN locations l USING (location_id) JOIN products p USING (product_id)
   SET s.current_stock = 10
 WHERE l.location_code = 'KTN' AND p.sku = 'LUB-007';


-- SQAD FS-3, SQAP TC3-06 and QAS1-04: Kuantan, LUB-005 = 20 (count 18 -> variance -2).
UPDATE location_stock s JOIN locations l USING (location_id) JOIN products p USING (product_id)
   SET s.current_stock = 20
 WHERE l.location_code = 'PHG' AND p.sku = 'LUB-005';


-- SQAD REL-2: Kuantan, LUB-006 = 3 (two staff sell 3 and 2 at the same time).
UPDATE location_stock s JOIN locations l USING (location_id) JOIN products p USING (product_id)
   SET s.current_stock = 3
 WHERE l.location_code = 'PHG' AND p.sku = 'LUB-006';


-- SQAD SEC-1 and SQAP QAS3-01 need a Kuantan sale for the Kota Bharu staff to try to open:
-- log in as admin, record any sale at Kuantan after the FS-1 block, and note its number (e.g. SAL-005).
