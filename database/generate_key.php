<?php
/** Prints a cryptographically secure APP_KEY. Copy it into .env (or the host's environment variables) yourself — nothing is written.
 *  Changing APP_KEY later makes already-encrypted channel tokens unreadable: re-enter them in Channels afterwards. */
echo 'APP_KEY=' . rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=') . "\n";
