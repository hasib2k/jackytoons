/*
 * Jacky Toons feed API (Vercel serverless function) – reads the real posts and reels of the Facebook Page.
 *   /api/posts?type=page                     -> page name, picture, cover, followers
 *   /api/posts?type=posts&limit=6[&after=..|&before=..]
 *   /api/posts?type=reels&limit=12[&after=..|&before=..]
 * Settings come from Vercel environment variables, never from the code:
 *   FB_PAGE_ID     the Page ID
 *   FB_PAGE_TOKEN  a Page access token that does not expire
 *   FB_API_VERSION optional, defaults to v26.0
 */
const PAGE_ID = process.env.FB_PAGE_ID || '';
const ACCESS_TOKEN = process.env.FB_PAGE_TOKEN || '';
const API_VERSION = process.env.FB_API_VERSION || 'v26.0';
const CACHE_SECONDS = 600; // Vercel's CDN asks Facebook again at most every 10 minutes per URL

function out(res, data, code = 200) {
  res.setHeader('Content-Type', 'application/json; charset=utf-8');
  res.setHeader('Cache-Control', code === 200
    ? `public, max-age=120, s-maxage=${CACHE_SECONDS}, stale-while-revalidate=86400`
    : 'no-store');
  res.status(code).send(JSON.stringify(data));
}

async function graph(path, params) {
  const qs = new URLSearchParams({ ...params, access_token: ACCESS_TOKEN });
  try {
    const r = await fetch(`https://graph.facebook.com/${API_VERSION}/${path}?${qs}`, { signal: AbortSignal.timeout(15000) });
    const data = await r.json().catch(() => null);
    if (r.ok && data && !data.error) return data;
    console.error('Facebook error', path, r.status, data && data.error && data.error.message);
  } catch (e) {
    console.error('Facebook request failed', path, e.message);
  }
  return null;
}

function paging(res) {
  const p = res.paging || {};
  return {
    next: p.next ? (p.cursors && p.cursors.after) || null : null,
    prev: p.previous ? (p.cursors && p.cursors.before) || null : null,
  };
}

const clean = v => String(v || '').replace(/[^A-Za-z0-9_\-=]/g, '');

module.exports = async (req, res) => {
  if (!PAGE_ID || !ACCESS_TOKEN) return out(res, { error: 'not_configured' }, 503);

  const q = req.query || {};
  const type = q.type || 'posts';
  const limit = Math.max(1, Math.min(30, parseInt(q.limit, 10) || 9));
  const after = clean(q.after);
  const before = clean(q.before);
  if (!['page', 'posts', 'reels'].includes(type)) return out(res, { error: 'bad_type' }, 400);

  const page = { limit: String(limit) };
  if (after) page.after = after;
  if (before) page.before = before;

  if (type === 'page') {
    const r = await graph(PAGE_ID, { fields: 'name,about,followers_count,fan_count,picture.type(large){url},cover{source}' });
    if (!r) return out(res, { error: 'facebook_failed' }, 502);
    return out(res, {
      name: r.name || '',
      about: r.about || '',
      followers: r.followers_count ?? r.fan_count ?? 0,
      picture: (r.picture && r.picture.data && r.picture.data.url) || '',
      cover: (r.cover && r.cover.source) || '',
    });
  }

  if (type === 'reels') {
    const full = 'id,description,created_time,permalink_url,picture,length,source,'
      + 'thumbnails{uri,is_preferred},'
      + 'reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0)';
    const r = await graph(`${PAGE_ID}/video_reels`, { ...page, fields: full })
      || await graph(`${PAGE_ID}/video_reels`, { ...page, fields: 'id,description,created_time,permalink_url,picture,length,thumbnails{uri,is_preferred}' });
    if (!r) return out(res, { error: 'facebook_failed' }, 502);
    const items = (r.data || []).map(v => {
      let thumb = v.picture || '';
      for (const t of (v.thumbnails && v.thumbnails.data) || []) {
        if (t.is_preferred) { thumb = t.uri; break; }
        if (!thumb) thumb = t.uri;
      }
      return {
        id: v.id,
        text: v.description || '',
        time: v.created_time || null,
        link: v.permalink_url
          ? 'https://www.facebook.com' + v.permalink_url.replace(/^https?:\/\/(www\.)?facebook\.com/, '')
          : 'https://www.facebook.com/reel/' + v.id,
        thumb,
        video: v.source || '',
        length: v.length != null ? Number(v.length) : null,
        reactions: v.reactions?.summary?.total_count ?? null,
        comments: v.comments?.summary?.total_count ?? null,
      };
    });
    return out(res, { items, ...paging(r) });
  }

  // posts (reels are shown in their own tab, so they are skipped here).
  // Facebook's /posts also returns the reels, so keep reading Facebook's next pages until
  // `limit` non-video posts are collected. Each request asks only for as many as are still
  // missing, so no post is ever skipped between pages.
  const fields = 'id,message,created_time,permalink_url,full_picture,'
    + 'attachments{media_type,type,media,subattachments.limit(4){media}},'
    + 'reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0),shares';
  const MAX_REQUESTS = 16;
  const items = [];
  let cursor = after;
  let more = true;
  for (let i = 0; i < MAX_REQUESTS && more && items.length < limit; i++) {
    const params = { limit: String(limit - items.length), fields };
    if (cursor) params.after = cursor;
    else if (before && i === 0) params.before = before;
    const r = await graph(`${PAGE_ID}/posts`, params);
    if (!r) {
      if (i === 0) return out(res, { error: 'facebook_failed' }, 502);
      break; // keep what was already collected; `next` still points at the failed page
    }
    collectPosts(r.data || [], items);
    const p = paging(r);
    more = !!p.next;
    cursor = p.next || cursor;
  }
  return out(res, { items, next: more ? cursor : null, prev: null });
};

function collectPosts(data, items) {
  for (const p of data) {
    const att = (p.attachments && p.attachments.data && p.attachments.data[0]) || {};
    const kind = `${att.media_type || ''} ${att.type || ''}`.toLowerCase();
    if (kind.includes('video') || kind.includes('reel')) continue;
    const images = [];
    for (const s of (att.subattachments && att.subattachments.data) || []) {
      if (s.media?.image?.src) images.push(s.media.image.src);
    }
    if (!images.length && p.full_picture) images.push(p.full_picture);
    items.push({
      id: p.id,
      text: p.message || '',
      time: p.created_time || null,
      link: p.permalink_url || 'https://www.facebook.com/' + p.id,
      images,
      reactions: p.reactions?.summary?.total_count ?? 0,
      comments: p.comments?.summary?.total_count ?? 0,
      shares: p.shares?.count ?? 0,
    });
  }
}
