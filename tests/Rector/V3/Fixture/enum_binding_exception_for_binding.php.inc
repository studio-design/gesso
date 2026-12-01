<?php

use Studio\Gesso\Exception\EnumBindingException;

throw EnumBindingException::forBinding($reason, 'message', $enumFqcn, previous: $previous);

$factory = EnumBindingException::forBinding(...);

?>
-----
<?php

use Studio\Gesso\Exception\EnumBindingException;

throw new EnumBindingException($reason, 'message', $enumFqcn, previous: $previous);

$factory = EnumBindingException::forBinding(...);

?>
