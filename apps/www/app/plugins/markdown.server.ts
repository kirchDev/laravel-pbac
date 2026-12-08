// "Copy page" and llms.txt lead to a page's address with `.md` at the end. duxt
// answers those on a server; a static site needs them written as files. The landing
// page is no docs page and has none.
export default defineNuxtPlugin(() => {
  const { path } = useRoute();
  if (path !== '/' && !path.endsWith('.html')) prerenderRoutes(`${path}.md`);
});
