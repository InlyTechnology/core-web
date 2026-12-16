<?php

namespace Inly\CoreWeb\StaffSignIn;

use RuntimeException;

/** core-auth answered the code with a client error: expired, spent, or not this sign-in's. */
class CodeRefused extends RuntimeException {}
