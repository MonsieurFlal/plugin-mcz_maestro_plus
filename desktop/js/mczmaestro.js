// SPDX-License-Identifier: GPL-3.0-or-later
$('#bt_mczmaestroSync').off('click.mczmaestro').on('click.mczmaestro', function () {
  var button = $(this)
  if (button.hasClass('disabled')) return
  button.addClass('disabled')

  function showResult(message, level) {
    $('#mczmaestroSyncResult')
      .removeClass('alert-info alert-success alert-danger')
      .addClass('alert-' + level).text(message).show()
  }

  function fail(message) {
    button.removeClass('disabled')
    showResult(message, 'danger')
  }

  showResult('{{Connexion au compte MCZ et synchronisation des poêles…}}', 'info')
  $.ajax({
    type: 'POST',
    url: 'plugins/mczmaestro/core/ajax/mczmaestro.ajax.php',
    dataType: 'json',
    data: { action: 'discover' },
    error: function () {
      fail('{{La synchronisation n’a pas pu être confirmée. Vérifiez les identifiants et les logs MCZ avant de réessayer.}}')
    },
    success: function (data) {
      if (data.state !== 'ok') {
        fail(data.result)
        return
      }
      button.removeClass('disabled')
      showResult(
        '{{Synchronisation terminée. Poêles créés : }}' + data.result.created +
        '{{ ; déjà présents : }}' + data.result.existing + '{{.}}',
        'success'
      )
    }
  })
})

$('#bt_mczmaestroDumpModel').off('click.mczmaestro').on('click.mczmaestro', function () {
  var button = $(this)
  if (button.hasClass('disabled')) return
  button.addClass('disabled')
  var result = $('#mczmaestroSyncResult')
  var dump = $('#mczmaestroModelDump')
  result.removeClass('alert-success alert-danger').addClass('alert-info')
    .text('{{Lecture du modèle MCZ…}}').show()
  $.ajax({
    type: 'POST',
    url: 'plugins/mczmaestro/core/ajax/mczmaestro.ajax.php',
    dataType: 'json',
    data: { action: 'dumpModels' },
    error: function () {
      button.removeClass('disabled')
      result.removeClass('alert-info').addClass('alert-danger').text('{{Export du modèle impossible. Consultez les logs MCZ.}}')
    },
    success: function (data) {
      button.removeClass('disabled')
      if (data.state !== 'ok') {
        result.removeClass('alert-info').addClass('alert-danger').text(data.result)
        return
      }
      result.removeClass('alert-info').addClass('alert-success')
        .text('{{Modèle exporté : copiez le JSON ci-dessous.}}')
      dump.val(data.result).show().trigger('focus').trigger('select')
    }
  })
})

$('#bt_mczmaestroDonate').off('click.mczmaestro keydown.mczmaestro').on('click.mczmaestro keydown.mczmaestro', function (event) {
  if (event.type === 'keydown') {
    if (event.key !== 'Enter' && event.key !== ' ') return
    event.preventDefault()
  }
  window.open('https://paypal.me/runningflal/2', '_blank', 'noopener,noreferrer')
})

function addCmdToTable(_cmd) {
  if (!isset(_cmd)) {
    var _cmd = { configuration: {} }
  }
  if (!isset(_cmd.configuration)) {
    _cmd.configuration = {}
  }
  var tr = '<tr class="cmd" data-cmd_id="' + init(_cmd.id) + '">'
  tr += '<td class="hidden-xs"><span class="cmdAttr" data-l1key="id"></span></td>'
  tr += '<td><div class="input-group">'
  tr += '<input class="cmdAttr form-control input-sm roundedLeft" data-l1key="name" placeholder="{{Nom de la commande}}">'
  tr += '<span class="input-group-btn"><a class="cmdAction btn btn-sm btn-default" data-l1key="chooseIcon" title="{{Choisir une icône}}"><i class="fas fa-icons"></i></a></span>'
  tr += '<span class="cmdAttr input-group-addon roundedRight" data-l1key="display" data-l2key="icon" style="font-size:19px;padding:0 5px 0 0!important;"></span>'
  tr += '</div></td>'
  tr += '<td>'
  tr += '<span class="type" type="' + init(_cmd.type) + '">' + jeedom.cmd.availableType() + '</span>'
  tr += '<span class="subType" subType="' + init(_cmd.subType) + '"></span>'
  tr += '</td>'
  tr += '<td><input class="cmdAttr form-control input-sm" data-l1key="logicalId" placeholder="{{Logical ID}}"' +
    (init(_cmd.logicalId) !== '' ? ' readonly' : '') + '></td>'
  tr += '<td>'
  tr += '<input class="cmdAttr form-control input-sm" data-l1key="unite" placeholder="{{Unité}}" style="width:90px;margin-bottom:3px;">'
  tr += '<input class="tooltips cmdAttr form-control input-sm expertModeVisible" data-l1key="configuration" data-l2key="minValue" placeholder="{{Min}}" style="width:45%;display:inline-block;">'
  tr += '<input class="tooltips cmdAttr form-control input-sm expertModeVisible" data-l1key="configuration" data-l2key="maxValue" placeholder="{{Max}}" style="width:45%;display:inline-block;">'
  tr += '</td>'
  tr += '<td>'
  tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isVisible" checked>{{Afficher}}</label> '
  tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isHistorized" checked>{{Historiser}}</label>'
  tr += '</td>'
  tr += '<td><span class="cmdAttr" data-l1key="htmlstate"></span></td>'
  tr += '<td>'
  if (is_numeric(_cmd.id)) {
    tr += '<a class="btn btn-default btn-xs cmdAction" data-action="configure"><i class="fas fa-cogs"></i></a> '
    tr += '<a class="btn btn-default btn-xs cmdAction" data-action="test"><i class="fas fa-rss"></i> {{Tester}}</a> '
  }
  tr += '<i class="fas fa-minus-circle pull-right cmdAction cursor" data-action="remove" title="{{Supprimer la commande}}"></i>'
  tr += '</td>'
  tr += '</tr>'
  $('#table_cmd tbody').append(tr)
  var row = $('#table_cmd tbody tr').last()
  row.setValues(_cmd, '.cmdAttr')
  jeedom.cmd.changeType(row, init(_cmd.subType))
}
