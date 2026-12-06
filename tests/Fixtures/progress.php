<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that writes its progress to stderr the way progress is written, with carriage returns, in one go, then
 * echoes its input until it ends.
 */

fwrite(\STDERR, "Downloading 10%\rDownloading 50%\rDownloading 100%\r\ndone\r\n\nbye\n");

while (false !== ($line = fgets(\STDIN))) {
    fwrite(\STDOUT, $line);
}
