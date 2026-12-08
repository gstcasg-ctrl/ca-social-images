#!/bin/sh
# One-time WordPress setup for casagargoyal.in
# Run once via a Hostinger cron job, then the cron and this script's marker are removed.
# Does only this: site title, permalinks, front page, Blog page, primary menu,
# and removal of the two WordPress sample items. Nothing else.

D=/home/u747251913/domains/casagargoyal.in/public_html
L=$D/_casg_setup2.log
[ -f "$D/_casg2_done" ] && exit 0
touch "$D/_casg2_done"

{
echo "=== started $(date) ==="

# remove WordPress sample content
HW=$(wp --path="$D" post list --post_type=post --name=hello-world --field=ID)
[ -n "$HW" ] && wp --path="$D" post delete "$HW" --force
SP=$(wp --path="$D" post list --post_type=page --name=sample-page --field=ID)
[ -n "$SP" ] && wp --path="$D" post delete "$SP" --force

# site identity
wp --path="$D" option update blogname 'CA Sagar Goyal'
wp --path="$D" option update blogdescription 'Chartered Accountant, Nangloi, Delhi'
wp --path="$D" option update timezone_string 'Asia/Kolkata'
wp --path="$D" rewrite structure '/%postname%/' --hard

# page ids
H=$(wp --path="$D" post list --post_type=page --name=home --field=ID)
S=$(wp --path="$D" post list --post_type=page --name=services --field=ID)
A=$(wp --path="$D" post list --post_type=page --name=about --field=ID)
C=$(wp --path="$D" post list --post_type=page --name=contact --field=ID)
B=$(wp --path="$D" post list --post_type=page --name=blog --field=ID)
if [ -z "$B" ]; then
  B=$(wp --path="$D" post create --post_type=page --post_title=Blog --post_name=blog --post_status=publish --porcelain)
fi
echo "ids home=$H services=$S about=$A contact=$C blog=$B"

# front page and posts page
wp --path="$D" option update show_on_front page
wp --path="$D" option update page_on_front "$H"
wp --path="$D" option update page_for_posts "$B"

# primary menu with short labels
wp --path="$D" menu delete primary 2>/dev/null
wp --path="$D" menu create Primary
wp --path="$D" menu item add-post primary "$H" --title=Home
wp --path="$D" menu item add-post primary "$S" --title=Services
wp --path="$D" menu item add-post primary "$B" --title=Blog
wp --path="$D" menu item add-post primary "$A" --title=About
wp --path="$D" menu item add-post primary "$C" --title=Contact
wp --path="$D" menu location assign primary primary

wp --path="$D" rewrite flush --hard
echo "=== SETUP2_COMPLETE $(date) ==="
} > "$L" 2>&1
