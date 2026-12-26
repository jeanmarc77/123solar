<?php
// Protocols the admin may save or include: those available in scripts/protocols/,
// same as the list proposed by admin_invt.php. Only these exact names are accepted
$whiteprotocols = array();
foreach (glob('../scripts/protocols/*.php') as $file) {
	$name = basename($file, '.php');
	if (!preg_match('/_checks|_startup/', $name)) {
		$whiteprotocols[] = $name;
	}
}
?>
