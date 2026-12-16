<?php

namespace Inly\CoreWeb\StaffSignIn;

use RuntimeException;

/** core-auth answered the code with invalid_grant: expired, spent, or not this sign-in's. */
class CodeRefused extends RuntimeException {}
