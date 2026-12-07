<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that ends with a failure once its input ends, having read nothing: the one to start for what needs a
 * process that fails after the transport that started it is gone.
 */

stream_get_contents(\STDIN);

exit(3);
