<?php
// Business constants that used to be copied into several files (and had drifted apart, A3-026).

// Old-price add-on menus ("Extra shoot (harga lama)", "Add on caramel (harga lama)"). They are sold but are not a cup, so they stay out of cup counts.
// The three ids were spread over create-transaction.php (2 of them), outlet_daily_recap.php (2) and daily_summary.php / notification.php (1 different one).
// New add-ons are recognised by their category (Topping / Add-on), see the regex in dashboard/statistic.php and abang/bonus.php.
const BUSINESS_NON_CUP_MENU_IDS = ['menu69112f46968b3', 'menu696797b22ff84', 'menu696797bda43f6'];

/** SQL fragment "td.menu_id NOT IN ('..', ..)" for the ids above (they are constants, never user input). */
function businessNonCupSql(string $column = 'td.menu_id'): string {
    return $column . " NOT IN ('" . implode("', '", BUSINESS_NON_CUP_MENU_IDS) . "')";
}
