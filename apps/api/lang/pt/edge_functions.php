<?php

return [
    'disabled' => 'As funções edge não estão ativadas nesta instalação.',
    'not_found' => 'Função não encontrada.',
    'unauthorized' => 'Esta função precisa de um utilizador autenticado ou de uma chave de API do projeto.',
    'unreachable' => 'O motor das funções edge não está acessível.',
    'timeout' => 'A função não respondeu a tempo.',
    'storage' => 'Não foi possível escrever o código da função: :reason',
    'reserved' => 'Este nome está reservado.',
    'slug' => 'O nome de uma função é feito de letras, algarismos, «-» e «_», começa por uma letra ou um algarismo (63 caracteres no máximo).',
    'path' => 'O caminho :path não é aceite (um caminho relativo de nomes simples, sem «..» nem ficheiro oculto).',
    'extension' => 'O ficheiro :path não tem uma extensão aceite.',
    'duplicate' => 'O ficheiro :path aparece duas vezes.',
    'too_large' => 'Os ficheiros de uma função pesam no máximo :max bytes.',
    'entrypoint' => 'O ponto de entrada :path não faz parte dos ficheiros.',
    'confirm' => 'Indique de novo o nome da função (confirm) para a eliminar.',
    'relay_secret_required' => 'No modo multiprojeto, as funções edge precisam de FUNCTIONS_RELAY_SECRET (o mesmo valor na API e no motor).',
    'invalid_path' => 'O caminho depois do nome da função não pode conter um segmento «.» ou «..».',
];
