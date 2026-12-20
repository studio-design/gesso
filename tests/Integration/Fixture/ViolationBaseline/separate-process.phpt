--TEST--
A PHPT test runs in a child process that does not report back (issue #865)
--FILE--
<?php
echo 'ok';
--EXPECT--
ok
