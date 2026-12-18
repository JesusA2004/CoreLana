<?php

test('la raíz redirige al inicio', function () {
    $this->get(route('home'))->assertRedirect('/inicio');
});
