(() => {
  const host = document.createElement('div');
  document.body.append(host);
  const ui = host.attachShadow({mode:'open'});
  ui.innerHTML = `<style>
    :host {font:14px/1.5 system-ui,sans-serif;color:#162c3e}
    button,textarea {font:inherit} button {cursor:pointer;border:1px solid #9baebb;border-radius:7px;background:white;color:#183448;padding:6px 12px}
    #open {position:fixed;right:16px;bottom:16px;z-index:2147483646;background:#17445a;color:white;border:0;box-shadow:0 2px 10px #0003}
    dialog {position:fixed;inset:0 auto 0 0;margin:0;box-sizing:border-box;width:min(400px,100vw);height:100%;max-width:none;max-height:none;overflow:auto;padding:20px;border:1px solid #b0bec7;border-radius:0 12px 12px 0;color:#162c3e}
    @media (prefers-reduced-motion:no-preference) {dialog[open] {animation:slide-in 180ms ease-out} @keyframes slide-in {from {transform:translateX(-100%)}}}
    h3 {font-size:15px;margin:18px 0 6px} ul {margin:0;padding:0;list-style:none} li {border-top:1px solid #ddd;padding:10px 0;overflow-wrap:anywhere} small {display:block;color:#506272}
    .message {white-space:pre-wrap} .thread {padding-left:10px;margin:8px 0;border-left:2px solid #d4e1e8} .reply-button {margin-top:5px}
    dialog::backdrop {background:#15283855} h2 {font-size:18px;margin:0} p {overflow-wrap:anywhere;margin:8px 0}
    textarea {box-sizing:border-box;width:100%;padding:8px;margin:5px 0;border:1px solid #879ca9;border-radius:5px}
    footer {display:flex;justify-content:flex-end;gap:8px} [type=submit] {background:#17445a;color:white} [type=submit]:disabled {opacity:.6;cursor:wait}
  </style><button id="open" aria-keyshortcuts="Control+Q">登记问题</button><dialog aria-labelledby="heading"><form>
    <h2 id="heading">登记页面问题</h2><p id="page"></p><label><span id="note-label">问题描述</span><textarea required maxlength="4000" rows="5"></textarea></label>
    <p role="alert"></p><footer><button type="button" id="cancel-reply" hidden>取消回复</button><button type="button" id="close">关闭</button><button type="submit" aria-keyshortcuts="Meta+Enter">保存到本机</button></footer>
  </form><section aria-labelledby="history"><h3 id="history">本页已登记的问题</h3><p id="count" aria-live="polite"></p><ul></ul></section></dialog>`;
  const get = selector => ui.querySelector(selector);
  const dialog = get('dialog'), open = get('#open'), note = get('textarea'), error = get('[role=alert]');
  const form = get('form'), submit = get('[type=submit]');
  let context;
  let saving = false;
  let loading = false;
  let history;
  let timer;
  let replyTo;
  let draft = '';
  const issueId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
  const post = (path, data) => fetch(path, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data), credentials:'omit'});
  const formatTime = time => new Date(time).toLocaleString('zh-CN');
  function setReply(issue) {
    if (saving || issue?.id === replyTo?.id) return;
    if (!replyTo) draft = note.value;
    replyTo = issue;
    context.id = issueId();
    get('#note-label').textContent = issue ? '回复：' + issue.note.slice(0, 65) : '问题描述';
    get('#cancel-reply').hidden = !issue;
    submit.textContent = issue ? '提交回复' : '保存到本机';
    note.value = issue ? '' : draft;
    error.textContent = '';
    note.focus();
    note.scrollIntoView({block:'nearest'});
  }
  function message(label, text, time) {
    const section = document.createElement('div'), meta = document.createElement('small');
    const content = document.createElement('p');
    section.className = 'thread';
    content.className = 'message';
    meta.textContent = label + (time ? ' · ' + formatTime(time) : '');
    content.textContent = text;
    section.append(meta, content);
    return section;
  }
  async function loadIssues(page) {
    if (loading) return;
    loading = true;
    try {
      const response = await post('/__page-review/list', {route:page.route});
      if (!response.ok) throw new Error();
      const issues = await response.json();
      if (context !== page || !dialog.open) return;
      const snapshot = JSON.stringify(issues);
      get('#count').textContent = issues.length ? '共 ' + issues.length + ' 条' : '本页尚未登记问题';
      if (history === snapshot) return;
      history = snapshot;
      get('ul').replaceChildren();
      const labels = {open:'待执行', pending:'待执行', in_progress:'处理中', processed:'已处理', completed:'已完成', resolved:'已解决', closed:'已关闭'};
      for (const issue of issues) {
        const item = document.createElement('li'), meta = document.createElement('small');
        const description = document.createElement('p');
        description.className = 'message';
        description.textContent = issue.note;
        meta.textContent = (labels[issue.status] || issue.status) + ' · ' + formatTime(issue.created_at);
        item.append(meta, description);
        if (issue.result) item.append(message('执行结果', issue.result, issue.processed_at));
        for (const [index, reply] of (issue.replies || []).entries()) {
          item.append(message('第 ' + (index + 1) + ' 次回复', reply.note, reply.created_at));
          if (reply.result) item.append(message('执行结果', reply.result, reply.processed_at));
        }
        const reply = document.createElement('button');
        reply.type = 'button';
        reply.className = 'reply-button';
        reply.textContent = '回复';
        reply.onclick = () => setReply(issue);
        item.append(reply);
        get('ul').append(item);
      }
    } catch {
      if (context === page && dialog.open) get('#count').textContent = '读取失败，正在重试…';
    } finally {
      loading = false;
    }
  }
  open.onclick = () => {
    if (dialog.open || saving) return;
    const hash = location.hash.split('?')[0];
    const route = location.pathname + (/^#\/?[\w/-]+$/.test(hash) ? hash : '');
    if (context?.route !== route) {
      note.value = draft = '';
      replyTo = undefined;
      get('#note-label').textContent = '问题描述';
      get('#cancel-reply').hidden = true;
      submit.textContent = '保存到本机';
    }
    const heading = document.querySelector('main h1, main h2, .el-breadcrumb__item:last-child, h1');
    context = {route, title:(heading?.textContent?.trim() || document.title).slice(0,250), id:issueId()};
    history = undefined;
    get('ul').replaceChildren();
    get('#count').textContent = '正在读取…';
    get('#page').textContent = context.title + ' · ' + route;
    error.textContent = '';
    dialog.showModal();
    loadIssues(context);
    timer = setInterval(() => loadIssues(context), 1000);
    note.focus();
  };
  get('#close').onclick = () => dialog.close();
  get('#cancel-reply').onclick = () => setReply(undefined);
  dialog.addEventListener('close', () => clearInterval(timer));
  window.addEventListener('keydown', event => {
    if (event.isComposing || event.altKey || event.shiftKey) return;
    const openShortcut = event.ctrlKey && !event.metaKey && event.key.toLowerCase() === 'q';
    const saveShortcut = dialog.open && event.metaKey && !event.ctrlKey && event.key === 'Enter';
    if (!openShortcut && !saveShortcut) return;
    event.preventDefault();
    event.stopPropagation();
    if (event.repeat) return;
    if (openShortcut) open.click();
    else if (!saving) form.requestSubmit(submit);
  }, true);
  form.onsubmit = async event => {
    event.preventDefault();
    if (saving || !dialog.open) return;
    if (!note.value.trim()) { error.textContent = '请填写内容'; return; }
    const replyId = replyTo?.id;
    saving = submit.disabled = note.readOnly = true;
    try {
      const response = await post('/__page-review', {...context,note:note.value,reply_to:replyId});
      if (response.status !== 204) throw new Error();
      note.value = '';
      if (replyId) {
        saving = false;
        setReply(undefined);
      }
      error.textContent = replyId ? '回复已提交，问题已回到待执行。' : '已保存到本机';
      context.id = issueId();
      loadIssues(context);
    } catch {
      error.textContent = '保存失败，内容已保留，请重试。';
    } finally {
      saving = submit.disabled = note.readOnly = false;
    }
  };
})();
