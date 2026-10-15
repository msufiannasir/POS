import Vue from "vue";
import VueCookies from "vue-cookies";
Vue.use(VueCookies);

export default (to, from, next) => {
  let accessToken = VueCookies.isKey("Stocky_token");
  if (!accessToken) {
    // "/app/sessions/signIn" is NOT a real SPA route — sending the user there
    // shows the 404 page. Redirect to the server-rendered login instead (same
    // as the logout / 401 handlers in main.js & login.js).
    window.location.href = "/login";
  } else {
    return next();
  }
};
