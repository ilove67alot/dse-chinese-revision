(function () {
  var root = document.getElementById('battle-root');
  var catalogNode = document.getElementById('battle-texts');
  if (!root || !catalogNode) return;

  var catalog = [];
  try { catalog = JSON.parse(catalogNode.textContent || '[]'); } catch (e) { catalog = []; }

  var KEY_HOST = 'dseBattleHost';
  var KEY_PLAYER = 'dseBattlePlayer';
  var KEY_CODE = 'dseBattleCode';
  var POLL_MS = 1500;
  var LABELS = ['甲', '乙', '丙', '丁'];
  var QTYPE = {
    word_to_meaning: '選出詞義',
    def_to_word: '選出詞語',
    sentence_to_word: '句中選詞'
  };

  var session = {
    host: sessionStorage.getItem(KEY_HOST) || '',
    player: sessionStorage.getItem(KEY_PLAYER) || '',
    code: sessionStorage.getItem(KEY_CODE) || ''
  };
  var draft = null;
  var state = null;
  var offset = 0;
  var sig = '';
  var busy = false;
  var errorText = '';
  var revealAt = 0;
  var hostPlayPref = false;
  var hostNamePref = '';

  function save() {
    if (session.host) sessionStorage.setItem(KEY_HOST, session.host); else sessionStorage.removeItem(KEY_HOST);
    if (session.player) sessionStorage.setItem(KEY_PLAYER, session.player); else sessionStorage.removeItem(KEY_PLAYER);
    if (session.code) sessionStorage.setItem(KEY_CODE, session.code); else sessionStorage.removeItem(KEY_CODE);
  }

  function esc(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (ch) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
    });
  }

  function api(action, extra) {
    var payload = Object.assign({ action: action }, extra || {});
    if (session.host) payload.host_token = session.host;
    if (session.player) payload.player_token = session.player;
    if (session.code && action !== 'create' && action !== 'join') payload.code = session.code;
    return fetch('/battle.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(payload),
      cache: 'no-store'
    }).then(function (res) {
      return res.json().catch(function () {
        return { ok: false, message: '暫時未能連接對戰服務，請稍後再試。' };
      });
    });
  }

  function signature(data) {
    return JSON.stringify({
      status: data.status,
      code: data.code,
      fanwen: data.fanwen_codes,
      players: (data.players || []).map(function (p) { return [p.id, p.nickname, p.score, p.gain, p.is_you]; }),
      question: data.question ? [
        data.question.index, data.question.correct_index, data.question.answered_count,
        data.question.your_choice, data.question.prompt
      ] : null
    });
  }

  function remaining() {
    if (!state || !state.question || !state.question.closes_at) return null;
    var closes = Date.parse(state.question.closes_at);
    if (isNaN(closes)) return null;
    return closes - (Date.now() + offset);
  }

  function updateTimer() {
    var node = root.querySelector('[data-timer]');
    var bar = root.querySelector('[data-bar]');
    if (!state || !state.question || !node) return;
    var opened = Date.parse(state.question.opened_at);
    var closes = Date.parse(state.question.closes_at);
    var total = (!isNaN(opened) && !isNaN(closes)) ? Math.max(1, closes - opened) : 20000;
    var left = remaining();
    var ratio = left == null ? 0 : Math.max(0, Math.min(1, left / total));
    var seconds = left == null ? 0 : Math.max(0, Math.ceil(left / 1000));
    if (state.question.correct_index != null) {
      node.textContent = '本題已揭曉';
    } else if (seconds > 0) {
      node.textContent = '剩餘 ' + seconds + ' 秒';
    } else {
      node.textContent = '時間到';
    }
    if (bar) bar.style.width = (ratio * 100) + '%';
    maybeReveal();
  }

  function maybeReveal() {
    if (!session.host || !state || state.status !== 'question' || !state.question) return;
    if (state.question.correct_index != null) return;
    var left = remaining();
    if (left == null || left > 0 || Date.now() < revealAt) return;
    revealAt = Date.now() + 2000;
    api('reveal').then(function (data) {
      if (data && data.ok && data.status) applyState(data);
    }).catch(function () { revealAt = Date.now(); });
  }

  function applyState(data) {
    state = data;
    errorText = '';
    var now = Date.parse(data.server_now);
    if (!isNaN(now)) offset = now - Date.now();
    if (draft === null) draft = (data.fanwen_codes || []).slice();
    sig = signature(data);
    paint();
    updateTimer();
  }

  function loop() {
    if (!session.code) return;
    api('state').then(function (data) {
      if (!data.ok) {
        errorText = data.message || '未能讀取房間。';
        if (data.error === 'forbidden') {
          session.host = '';
          session.player = '';
          session.code = '';
          state = null;
          draft = null;
          save();
        }
        sig = '';
        paint();
        return;
      }
      var next = signature(data);
      var now = Date.parse(data.server_now);
      if (!isNaN(now)) offset = now - Date.now();
      state = data;
      if (draft === null) draft = (data.fanwen_codes || []).slice();
      if (next !== sig) {
        sig = next;
        errorText = '';
        paint();
      }
      updateTimer();
    }).catch(function () {
      errorText = '暫時未能連接對戰服務，請稍後再試。';
      paint();
    });
  }

  function run(action, extra) {
    if (busy) return;
    busy = true;
    errorText = '';
    if (action === 'join') session.host = '';
    if (action === 'create') session.player = '';
    api(action, extra).then(function (data) {
      busy = false;
      if (!data.ok) {
        errorText = data.message || '未能完成這個操作，請再試一次。';
        paint();
        return;
      }
      if (action === 'create') {
        session.host = data.host_token;
        session.player = '';
        session.code = data.code;
        draft = [];
        save();
        loop();
        return;
      }
      if (action === 'join') {
        session.player = data.player_token;
        session.host = '';
        session.code = data.code;
        draft = null;
        save();
        loop();
        return;
      }
      if (data.status) applyState(data);
      else loop();
    }).catch(function () {
      busy = false;
      errorText = '暫時未能連接對戰服務，請稍後再試。';
      paint();
    });
  }

  /** Create a room. When play is true the host also joins as a participant, keeping both tokens. */
  function startCreate(play, nickname) {
    if (busy) return;
    nickname = (nickname || '').trim();
    hostPlayPref = !!play;
    hostNamePref = nickname;
    if (play && nickname === '') {
      errorText = '請先輸入你的名字，才能一同作答。';
      paint();
      return;
    }
    busy = true;
    errorText = '';
    session.player = '';
    api('create').then(function (data) {
      if (!data.ok) {
        busy = false;
        errorText = data.message || '未能完成這個操作，請再試一次。';
        paint();
        return;
      }
      session.host = data.host_token;
      session.player = '';
      session.code = data.code;
      draft = [];
      if (!play) {
        busy = false;
        save();
        loop();
        return;
      }
      api('join', { code: data.code, nickname: nickname }).then(function (joined) {
        busy = false;
        if (joined && joined.ok) {
          session.player = joined.player_token;
        } else {
          errorText = (joined && joined.message) || '已建立房間，但未能以參加者身分加入，你仍可主持。';
        }
        save();
        loop();
      }).catch(function () {
        busy = false;
        errorText = '已建立房間，但未能以參加者身分加入，你仍可主持。';
        save();
        loop();
      });
    }).catch(function () {
      busy = false;
      errorText = '暫時未能連接對戰服務，請稍後再試。';
      paint();
    });
  }

  function leave() {
    session.host = '';
    session.player = '';
    session.code = '';
    state = null;
    draft = null;
    sig = '';
    save();
    paint();
  }

  function board(players) {
    if (!players.length) return '<p class="muted">還沒有學生加入。</p>';
    return '<ol class="battle-board">' + players.map(function (player, index) {
      var gain = player.gain == null ? '' : '<span class="gain">' + (player.gain > 0 ? '+' + player.gain : '+0') + '</span>';
      return '<li class="' + (player.is_you ? 'is-me' : '') + '">' +
        '<span class="rank">' + (index + 1) + '</span>' +
        '<span class="name">' + esc(player.nickname) + '</span>' +
        gain +
        '<span class="pts">' + esc(player.score) + '</span></li>';
    }).join('') + '</ol>';
  }

  function questionBlock(data) {
    var q = data.question;
    var revealed = q.correct_index != null;
    var left = remaining();
    var locked = revealed || q.your_choice != null || (left != null && left <= 0) || !session.player;
    var options = q.options.map(function (text, index) {
      var cls = 'battle-option';
      if (q.your_choice === index) cls += ' is-picked';
      if (revealed && q.correct_index === index) cls += ' is-correct';
      else if (revealed && q.your_choice === index) cls += ' is-wrong-pick';
      return '<button type="button" class="' + cls + '" data-act="answer" data-choice="' + index + '"' +
        (locked ? ' disabled' : '') + '>' +
        '<span class="mark">' + LABELS[index] + '</span><span>' + esc(text) + '</span></button>';
    }).join('');
    var note = '';
    if (session.player && q.your_choice != null && !revealed) note = '<p class="muted">已送出答案，請等候揭曉。</p>';
    else if (session.player && !revealed && left != null && left <= 0) note = '<p class="muted">時間到，等待主持揭曉。</p>';
    else if (!session.player && !session.host) note = '<p class="muted">請等候這一題結束。</p>';
    var result = '';
    if (revealed && session.player) {
      if (q.your_points == null) result = '<p>你未有作答。</p>';
      else if (q.your_points > 0) result = '<p>答對了，+' + q.your_points + ' 分。</p>';
      else result = '<p>答錯了。</p>';
    }
    var hostBar = '';
    if (session.host && !revealed) {
      hostBar = '<div class="hero-actions"><button type="button" class="btn btn-primary" data-act="reveal">揭曉答案</button>' +
        '<span class="muted small">已作答 ' + q.answered_count + ' / ' + data.players.length + '</span></div>';
    } else if (session.host && revealed && data.status === 'reveal') {
      var last = q.index >= q.total;
      hostBar = '<div class="hero-actions"><button type="button" class="btn btn-primary" data-act="next">' +
        (last ? '完成並顯示排名' : '下一題') + '</button></div>';
    }
    return '<p class="battle-progress">第 ' + q.index + ' / ' + q.total + ' 題' +
      (QTYPE[q.qtype] ? ' · ' + esc(QTYPE[q.qtype]) : '') + '</p>' +
      '<p class="battle-time" data-timer> </p>' +
      '<div class="battle-bar" aria-hidden="true"><span data-bar></span></div>' +
      '<p class="q-prompt">' + esc(q.prompt) + '</p>' +
      '<div class="battle-options">' + options + '</div>' + note + result + hostBar;
  }

  function paint() {
    var html = '';
    if (errorText) html += '<p class="battle-error">' + esc(errorText) + '</p>';

    if (!session.code || !state) {
      html += '<div class="battle-split">' +
        '<section class="battle-sheet"><h2>我是主持</h2><p>建立房間後，把代碼讀給學生。</p>' +
        '<form data-act="create" class="battle-join">' +
        '<label class="battle-check"><input type="checkbox" name="host_play"' + (hostPlayPref ? ' checked' : '') + '> 我也要一同作答</label>' +
        '<label class="battle-host-name"' + (hostPlayPref ? '' : ' hidden') + '>名字<input name="host_nickname" type="text" maxlength="16" autocomplete="nickname" value="' + esc(hostNamePref) + '"></label>' +
        '<button class="btn btn-primary" type="submit">建立房間</button></form>' +
        '<p class="muted small">只開房不作答，就不用勾選。</p></section>' +
        '<section class="battle-sheet"><h2>我是學生</h2>' +
        '<form data-act="join" class="battle-join">' +
        '<label>房間代碼<input name="code" type="text" maxlength="8" autocomplete="off" autocapitalize="characters" spellcheck="false" required></label>' +
        '<label>名字<input name="nickname" type="text" maxlength="16" autocomplete="nickname" required></label>' +
        '<button class="btn btn-primary" type="submit">加入</button></form>' +
        '<p class="muted small">代碼為 4 至 6 位，不含 0、1、I、L、O。</p></section></div>';
      root.innerHTML = html;
      return;
    }

    var fanwen = (state.fanwen || []).map(function (item) { return item.title; }).join('、');
    html += '<p class="battle-kicker">房間 ' + esc(state.code) + (fanwen ? ' · ' + esc(fanwen) : '') + '</p>';

    if (state.status === 'ended') {
      html += '<section class="battle-sheet"><h2>對戰已結束</h2><p>主持已離開，這一場到此為止。</p>' +
        board(state.players || []) +
        '<div class="hero-actions"><button type="button" class="btn" data-act="leave">返回</button></div></section>';
      root.innerHTML = html;
      return;
    }

    if (state.status === 'lobby') {
      html += '<section class="battle-sheet battle-lobby"><p class="muted">房間代碼</p>' +
        '<p class="battle-code">' + esc(state.code) + '</p>' +
        '<p>把代碼讀給學生。他們在此頁輸入代碼和名字即可加入。開始後不能再加入。</p>';
      if (session.host) {
        html += '<div class="battle-texts">';
        catalog.forEach(function (item) {
          var on = draft && draft.indexOf(item.code) !== -1;
          html += '<label class="battle-text"><input type="checkbox" data-code="' + esc(item.code) + '"' +
            (on ? ' checked' : '') + '> <span>' + esc(item.title) + '</span></label>';
        });
        html += '</div><div class="hero-actions">' +
          '<button type="button" class="btn btn-small" data-act="all">全選</button>' +
          '<button type="button" class="btn btn-small" data-act="none">清除</button>' +
          '<button type="button" class="btn btn-primary" data-act="start">開始對戰</button>' +
          '<button type="button" class="btn" data-act="end">結束對戰</button></div>';
      } else {
        html += '<p>已加入，請等主持開始。</p>';
        html += '<div class="hero-actions"><button type="button" class="btn" data-act="leave">離開</button></div>';
      }
      html += '</section>';
      html += '<section><h2 class="section-title">已加入 ' + (state.players || []).length + ' 人</h2>' +
        board(state.players || []) + '</section>';
      root.innerHTML = html;
      return;
    }

    if (state.status === 'finished') {
      html += '<section class="score-card"><p class="eyebrow">最終排名</p>' + board(state.players || []) + '</section>';
      if (state.question) html += '<section class="battle-sheet">' + questionBlock(state) + '</section>';
      html += '<div class="hero-actions">';
      if (session.host) html += '<button type="button" class="btn" data-act="end">結束對戰</button>';
      html += '<button type="button" class="btn" data-act="leave">返回</button></div>';
      root.innerHTML = html;
      updateTimer();
      return;
    }

    if (state.question && (state.status === 'question' || state.status === 'reveal')) {
      html += '<section class="battle-sheet">' + questionBlock(state) + '</section>';
      if (state.status === 'reveal' || session.host) {
        html += '<section><h2 class="section-title">' + (state.status === 'reveal' ? '得分' : '分數') + '</h2>' +
          board(state.players || []) + '</section>';
      }
      if (session.host) {
        html += '<div class="hero-actions"><button type="button" class="btn" data-act="end">結束對戰</button></div>';
      }
      root.innerHTML = html;
      updateTimer();
      return;
    }

    html += '<p class="empty">房間狀態未能顯示。</p>';
    root.innerHTML = html;
  }

  root.addEventListener('click', function (event) {
    var button = event.target.closest('[data-act]');
    if (!button || button.disabled) return;
    var act = button.dataset.act;
    if (act === 'start') run('start', { codes: draft || [] });
    else if (act === 'reveal') run('reveal');
    else if (act === 'next') run('next');
    else if (act === 'end') run('end');
    else if (act === 'leave') leave();
    else if (act === 'answer') run('answer', { choice: Number(button.dataset.choice) });
    else if (act === 'all' || act === 'none') {
      draft = act === 'all' ? catalog.map(function (item) { return item.code; }) : [];
      sig = '';
      paint();
      if (draft.length) api('texts', { codes: draft });
    }
  });

  root.addEventListener('change', function (event) {
    var box = event.target;
    if (!box.matches) return;
    if (box.matches('input[name="host_play"]')) {
      hostPlayPref = box.checked;
      var nameField = root.querySelector('.battle-host-name');
      var nameInput = root.querySelector('input[name="host_nickname"]');
      if (nameField) nameField.hidden = !box.checked;
      if (box.checked && nameInput) nameInput.focus();
      return;
    }
    if (!box.matches('input[data-code]')) return;
    draft = Array.prototype.map.call(
      root.querySelectorAll('input[data-code]:checked'),
      function (input) { return input.getAttribute('data-code'); }
    );
    if (draft.length) api('texts', { codes: draft });
  });

  root.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form) return;
    if (form.dataset.act === 'create') {
      event.preventDefault();
      startCreate(form.host_play && form.host_play.checked, form.host_nickname ? form.host_nickname.value : '');
      return;
    }
    if (form.dataset.act !== 'join') return;
    event.preventDefault();
    run('join', { code: form.code.value, nickname: form.nickname.value });
  });

  paint();
  if (session.code) loop();
  setInterval(loop, POLL_MS);
  setInterval(updateTimer, 200);
})();
