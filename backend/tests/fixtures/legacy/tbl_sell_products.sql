-- phpMyAdmin SQL Dump (test fixture)
CREATE TABLE `tbl_sell_products` (
  `SellProduct_id` int(10) UNSIGNED NOT NULL,
  `Quantity` double NOT NULL
);
INSERT INTO `tbl_sell_products` (`SellProduct_id`, `Quantity`, `Item_id`, `Cost_price`, `Created_date`, `Description`, `Profit`, `shop_id`, `Seller`, `seller_id`, `status`, `Updated_date`, `unpaid`) VALUES
(1, 25, 189, 200, '2025-05-27', NULL, 2500, 3, 4, 4, 'ON', NULL, 0),
(2, 2, 212, 500, '2025-05-28', NULL, 545.454, 3, 6, 6, 'ON', NULL, 0),
(3, 4, 300, 1000, '2025-06-01', 'it''s fine', 800, 3, 7, 7, 'ON', NULL, 0),
(4, 1, 189, 200, '2025-06-02', NULL, 100, 3, 4, 4, 'OFF', NULL, 0),
(5, 1, 189, 200, '2025-06-02', NULL, 100, 4, NULL, NULL, 'ON', NULL, 0),
(6, 1, 189, 200, '2025-06-02', NULL, 100, 3, 3, 3, 'ON', NULL, 0),
(7, 3, 999, 100, '2025-06-03', NULL, 60, 3, 4, 4, 'ON', NULL, 0),
(8, 0, 189, 200, '2025-06-03', NULL, 0, 3, 4, 4, 'ON', NULL, 0);
COMMIT;
