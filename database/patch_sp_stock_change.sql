-- PATCH for a database imported from iptb_lsms.sql before the stored procedure was added back.
-- The triggers on delivery_items, sale_items and stock_adjustments call sp_stock_change.
-- Without it, saving a delivery (Module 2), a sale or an adjustment (Module 3) fails with
-- "PROCEDURE iptb_lsms.sp_stock_change does not exist".
-- Import it with phpMyAdmin > iptb_lsms > Import. Safe to run more than once.
USE iptb_lsms;

DELIMITER $$
DROP PROCEDURE IF EXISTS `sp_stock_change`$$
CREATE PROCEDURE `sp_stock_change` (IN `p_location` INT, IN `p_product` INT, IN `p_delta` INT)
BEGIN
  DECLARE v_stock INT DEFAULT 0;
  DECLARE v_msg   VARCHAR(200);
  INSERT IGNORE INTO location_stock (location_id, product_id, opening_stock, opening_date, current_stock)
  VALUES (p_location, p_product, 0, CURDATE(), 0);
  SELECT current_stock INTO v_stock FROM location_stock
   WHERE location_id = p_location AND product_id = p_product FOR UPDATE;
  IF v_stock + p_delta < 0 THEN
    SET v_msg = CONCAT('Stock would drop below 0 (', v_stock, ' pack(s) in stock, change ', p_delta, ').');
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
  END IF;
  UPDATE location_stock SET current_stock = v_stock + p_delta
   WHERE location_id = p_location AND product_id = p_product;
END$$
DELIMITER ;
