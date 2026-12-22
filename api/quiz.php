<?php
declare(strict_types=1);
require_once __DIR__ . '/_lib/layout.php';

const QUIZ_SIZES = [10, 20, 30];

$fanwen = query_param('fanwen');
$category = query_param('category');
$size = (int) query_param('size', '10');
$titles = fanwen_titles();
if (!isset($titles[$fanwen])) {
    $fanwen = '';
}
if (!in_array($category, VOCAB_CATEGORIES, true)) {
    $category = '';
}
if (!in_array($size, QUIZ_SIZES, true)) {
    $size = 10;
}

$allVocab = get_all_vocab();
$byId = array_column($allVocab, null, 'id');

/** Picks three wrong definitions, preferring the same 範文 so options look plausible. */
function build_options(array $entry, array $allVocab): array
{
    $correct = $entry['definition'];
    $sameFanwen = [];
    $others = [];
    foreach ($allVocab as $v) {
        $d = $v['definition'];
        if ($d === $correct || mb_strpos($d, $correct) !== false || mb_strpos($correct, $d) !== false) {
            continue;
        }
        if ($v['fanwen_code'] === $entry['fanwen_code']) {
            $sameFanwen[$d] = true;
        } else {
            $others[$d] = true;
        }
    }
    $pool = array_keys($sameFanwen);
    shuffle($pool);
    $wrong = array_slice($pool, 0, 3);
    if (count($wrong) < 3) {
        $rest = array_keys($others);
        shuffle($rest);
        $wrong = array_merge($wrong, array_slice($rest, 0, 3 - count($wrong)));
    }
    $options = array_merge([$correct], $wrong);
    shuffle($options);
    return $options;
}

function quiz_explanation(array $entry, array $titles): string
{
    $bits = [];
    $bits[] = '「' . $entry['word'] . '」在這句解作「' . $entry['definition'] . '」。';
    if (!empty($entry['tongjia'])) {
        $bits[] = '這是通假字，通「' . $entry['tongjia'] . '」。';
    }
    if (!empty($entry['pos'])) {
        $bits[] = '詞性：' . $entry['pos'] . '。';
    }
    $cats = array_values(array_intersect($entry['categories'] ?? [], VOCAB_CATEGORIES));
    if ($cats) {
        $bits[] = '類別：' . implode('、', $cats) . '。';
    }
    if (!empty($entry['note'])) {
        $note = rtrim((string) $entry['note'], "。．. ");
        $bits[] = $note . '。';
    }
    $title = $titles[$entry['fanwen_code']] ?? '';
    if ($title !== '') {
        $bits[] = '出自《' . $title . '》。';
    }
    return implode('', $bits);
}

function quiz_pack(array $state): string
{
    return rtrim(strtr(base64_encode(json_encode($state, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
}

function quiz_unpack(string $pack): ?array
{
    if ($pack === '') {
        return null;
    }
    $raw = base64_decode(strtr($pack, '-_', '+/'), true);
    if ($raw === false) {
        return null;
    }
    $state = json_decode($raw, true);
    return is_array($state) ? $state : null;
}

function quiz_hidden_filters(string $fanwen, string $category, int $size): void
{
    echo '<input type="hidden" name="fanwen" value="' . h($fanwen) . '">';
    echo '<input type="hidden" name="category" value="' . h($category) . '">';
    echo '<input type="hidden" name="size" value="' . $size . '">';
}

$nickname = mb_substr(query_param('nickname'), 0, 40);
$action = query_param('quiz_action');
$state = quiz_unpack(query_param('pack'));
$phase = 'setup';
$current = null;
$chosen = '';
$isCorrect = false;
$results = null;
$score = 0;
$saved = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $state !== null) {
    $ids = [];
    foreach ((array) ($state['ids'] ?? []) as $id) {
        if (is_string($id) && isset($byId[$id])) {
            $ids[] = $id;
        }
    }
    $ids = array_slice($ids, 0, max(QUIZ_SIZES));
    $optionsMap = is_array($state['options'] ?? null) ? $state['options'] : [];
    $answers = is_array($state['answers'] ?? null) ? $state['answers'] : [];
    $index = max(0, (int) ($state['index'] ?? 0));
    $fanwen = isset($titles[$state['fanwen'] ?? '']) ? (string) $state['fanwen'] : $fanwen;
    $category = in_array($state['category'] ?? '', VOCAB_CATEGORIES, true) ? (string) $state['category'] : $category;
    $size = in_array((int) ($state['size'] ?? 0), QUIZ_SIZES, true) ? (int) $state['size'] : $size;
    $postedNickname = mb_substr(query_param('nickname'), 0, 40);
    $nickname = $postedNickname !== '' ? $postedNickname : mb_substr((string) ($state['nickname'] ?? ''), 0, 40);

    if ($ids && $index < count($ids)) {
        $currentId = $ids[$index];
        $current = $byId[$currentId];
        $opts = [];
        foreach ((array) ($optionsMap[$currentId] ?? []) as $opt) {
            if (is_string($opt) && $opt !== '') {
                $opts[] = $opt;
            }
        }
        if (count($opts) < 2) {
            $opts = build_options($current, $allVocab);
            $optionsMap[$currentId] = $opts;
        }

        if ($action === 'answer') {
            $picked = query_param('choice');
            if ($picked !== '' && in_array($picked, $opts, true)) {
                $answers[$currentId] = $picked;
            } else {
                $answers[$currentId] = '';
            }
            $chosen = (string) $answers[$currentId];
            $isCorrect = $chosen === $current['definition'];
            $phase = 'explain';
        } elseif ($action === 'next') {
            $index++;
            if ($index >= count($ids)) {
                $phase = 'done';
            } else {
                $phase = 'question';
                $current = $byId[$ids[$index]];
            }
        } else {
            $phase = 'question';
        }
    } else {
        $phase = 'done';
    }

    $state = [
        'ids' => $ids,
        'options' => $optionsMap,
        'answers' => $answers,
        'index' => $index,
        'fanwen' => $fanwen,
        'category' => $category,
        'size' => $size,
        'nickname' => $nickname,
    ];

    if ($phase === 'done') {
        $results = [];
        $score = 0;
        foreach ($ids as $id) {
            $entry = $byId[$id];
            $picked = is_string($answers[$id] ?? null) ? $answers[$id] : '';
            $ok = $picked === $entry['definition'];
            $score += $ok ? 1 : 0;
            $results[] = ['entry' => $entry, 'chosen' => $picked, 'correct' => $ok];
        }
        $saved = save_attempt('vocab', $fanwen, $category, $score, count($results), $nickname);
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $pool = filter_vocab($allVocab, $fanwen, $category);
    shuffle($pool);
    $questions = array_slice($pool, 0, $size);
    if ($questions) {
        $ids = [];
        $optionsMap = [];
        foreach ($questions as $v) {
            $ids[] = $v['id'];
            $optionsMap[$v['id']] = build_options($v, $allVocab);
        }
        $state = [
            'ids' => $ids,
            'options' => $optionsMap,
            'answers' => [],
            'index' => 0,
            'fanwen' => $fanwen,
            'category' => $category,
            'size' => $size,
            'nickname' => $nickname,
        ];
        $current = $questions[0];
        $phase = 'question';
    } else {
        $phase = 'empty';
    }
}

render_header('字詞測驗', 'quiz');
?>
<h1 class="page-title">字詞測驗</h1>
<p class="lead">隨機抽題。每答一題，立即看到正解和解釋，方便即時改正。</p>

<?php if ($phase === 'done' && $results !== null): ?>
  <?php $total = count($results); ?>
  <section class="score-card">
    <p class="score"><strong><?= $score ?></strong> / <?= $total ?></p>
    <p><?= $total && $score === $total ? '全對，做得好！' : '看看下面的解說，再試一次吧。' ?></p>
    <?php if ($saved): ?><p class="muted small">成績已記錄。</p><?php endif; ?>
    <div class="hero-actions">
      <a class="btn btn-primary" href="/quiz.php?<?= h(http_build_query(['fanwen' => $fanwen, 'category' => $category, 'size' => $size])) ?>">再做一次</a>
      <a class="btn" href="/flashcards.php?<?= h(http_build_query(['fanwen' => $fanwen, 'category' => $category])) ?>">用字詞卡溫習</a>
    </div>
  </section>
  <ol class="result-list">
    <?php foreach ($results as $r): $v = $r['entry']; ?>
      <li class="result <?= $r['correct'] ? 'is-correct' : 'is-wrong' ?>">
        <p class="q-sentence"><?= highlight((string) $v['sentence'], $v['word']) ?> <span class="muted small">（<?= h($titles[$v['fanwen_code']] ?? '') ?>）</span></p>
        <p>「<?= h($v['word']) ?>」：<strong><?= h($v['definition']) ?></strong><?= $v['tongjia'] ? '（通「' . h($v['tongjia']) . '」）' : '' ?> <span class="muted small"><?= h($v['pos']) ?></span></p>
        <?php if (!$r['correct']): ?>
          <p class="your-answer">你的答案：<?= $r['chosen'] !== '' ? h($r['chosen']) : '（未作答）' ?></p>
        <?php endif; ?>
        <p class="muted small"><?= h(quiz_explanation($v, $titles)) ?></p>
      </li>
    <?php endforeach; ?>
  </ol>
<?php elseif ($phase === 'explain' && $current !== null && $state !== null): ?>
  <?php
    $total = count($state['ids']);
    $index = (int) $state['index'];
    $opts = $state['options'][$current['id']] ?? [];
    $last = $index >= $total - 1;
  ?>
  <p class="quiz-progress">第 <?= $index + 1 ?> ／ <?= $total ?> 題</p>
  <ol class="question-list" style="counter-reset: q <?= $index ?>">
    <li class="question <?= $isCorrect ? 'is-correct' : 'is-wrong' ?>">
      <p class="q-sentence"><?= highlight((string) $current['sentence'], $current['word']) ?> <span class="muted small">（<?= h($titles[$current['fanwen_code']] ?? '') ?>）</span></p>
      <p class="q-prompt">句中「<?= h($current['word']) ?>」的意思是：</p>
      <div class="options">
        <?php foreach ($opts as $opt): ?>
          <?php
            $cls = 'option';
            if ($opt === $current['definition']) {
                $cls .= ' is-answer';
            } elseif ($opt === $chosen) {
                $cls .= ' is-picked-wrong';
            }
          ?>
          <div class="<?= $cls ?>"><span><?= h($opt) ?></span></div>
        <?php endforeach; ?>
      </div>
      <div class="answer-box">
        <p><strong><?= $isCorrect ? '答對了。' : '再看一次。' ?></strong>
          <?php if (!$isCorrect): ?>你選了「<?= $chosen !== '' ? h($chosen) : '（未作答）' ?>」。<?php endif; ?>
          正解是「<?= h($current['definition']) ?>」。</p>
        <p class="muted"><?= h(quiz_explanation($current, $titles)) ?></p>
      </div>
    </li>
  </ol>
  <form method="post" action="/quiz.php" class="quiz-form">
    <?php quiz_hidden_filters($fanwen, $category, $size); ?>
    <input type="hidden" name="nickname" value="<?= h($nickname) ?>">
    <input type="hidden" name="pack" value="<?= h(quiz_pack($state)) ?>">
    <input type="hidden" name="quiz_action" value="next">
    <div class="submit-row">
      <button class="btn btn-primary" type="submit"><?= $last ? '查看成績' : '下一題' ?></button>
    </div>
  </form>
<?php elseif ($phase === 'question' && $current !== null && $state !== null): ?>
  <?php
    $total = count($state['ids']);
    $index = (int) $state['index'];
    $opts = $state['options'][$current['id']] ?? build_options($current, $allVocab);
  ?>
  <form class="filters" method="get" action="/quiz.php">
    <label>範文 <?= fanwen_select($fanwen) ?></label>
    <label>類別 <?= category_select($category) ?></label>
    <label>題數
      <select name="size"><?php foreach (QUIZ_SIZES as $n): ?><option value="<?= $n ?>"<?= $n === $size ? ' selected' : '' ?>><?= $n ?> 題</option><?php endforeach; ?></select>
    </label>
    <button class="btn" type="submit">重新出題</button>
  </form>
  <p class="quiz-progress">第 <?= $index + 1 ?> ／ <?= $total ?> 題</p>
  <form method="post" action="/quiz.php" class="quiz-form">
    <?php quiz_hidden_filters($fanwen, $category, $size); ?>
    <?php if ($index > 0): ?><input type="hidden" name="nickname" value="<?= h($nickname) ?>"><?php endif; ?>
    <input type="hidden" name="pack" value="<?= h(quiz_pack($state)) ?>">
    <input type="hidden" name="quiz_action" value="answer">
    <ol class="question-list" style="counter-reset: q <?= $index ?>">
      <li class="question">
        <p class="q-sentence"><?= highlight((string) $current['sentence'], $current['word']) ?> <span class="muted small">（<?= h($titles[$current['fanwen_code']] ?? '') ?>）</span></p>
        <p class="q-prompt">句中「<?= h($current['word']) ?>」的意思是：</p>
        <div class="options">
          <?php foreach ($opts as $opt): ?>
            <label class="option"><input type="radio" name="choice" value="<?= h($opt) ?>" required> <span><?= h($opt) ?></span></label>
          <?php endforeach; ?>
        </div>
      </li>
    </ol>
    <div class="submit-row">
      <?php if ($index === 0): ?>
        <label>姓名或班別（選填）<input type="text" name="nickname" maxlength="40" autocomplete="nickname" value="<?= h($nickname) ?>"></label>
      <?php endif; ?>
      <button class="btn btn-primary" type="submit">確認答案</button>
    </div>
  </form>
<?php else: ?>
  <form class="filters" method="get" action="/quiz.php">
    <label>範文 <?= fanwen_select($fanwen) ?></label>
    <label>類別 <?= category_select($category) ?></label>
    <label>題數
      <select name="size"><?php foreach (QUIZ_SIZES as $n): ?><option value="<?= $n ?>"<?= $n === $size ? ' selected' : '' ?>><?= $n ?> 題</option><?php endforeach; ?></select>
    </label>
    <button class="btn" type="submit">重新出題</button>
  </form>
  <p class="empty">沒有符合條件的字詞，請改選其他範文或類別。</p>
<?php endif; ?>
<?php
render_footer();
