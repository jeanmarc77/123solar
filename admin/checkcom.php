<?php
/**
 * /srv/http/123solar/admin/checkcom.php
 *
 * @package default
 */


/**
 * The port, the address and the communication options are put as they are in
 * the command line of the com. apps and between quotes in the config file.
 * Refuse the characters that would start another command or end the quotes :
 * | & ; < > ( ) $ ` \ " ' and the control characters
 *
 * @param string $value
 * @return boolean
 */
function checkcom($value) {
	return !preg_match('/[|&;<>()$`\\\\"\'\x00-\x1F\x7F]/', $value);
}


?>
