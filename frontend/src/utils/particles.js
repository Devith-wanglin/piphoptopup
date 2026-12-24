// Enough for lights that move this slowly. Every picture costs battery, so there are no more than needed.
const FRAMES_PER_SECOND = 24;

// One light for so many square pixels: about 20 on a phone. A big screen gets no more than MAX_LIGHTS.
const AREA_PER_LIGHT = 15_000;
const MAX_LIGHTS = 70;

const COLORS = ['#818cf8', '#a78bfa', '#6366f1'];

const random = (min, max) => min + Math.random() * (max - min);

/** Positions and speeds are parts of the screen, so they still fit after a phone was turned. */
const createLight = (_, index) => ({
  x: Math.random(),
  y: Math.random(),
  radius: random(0.8, 2.2),
  speed: random(0.006, 0.02),
  twinkle: random(0.4, 1.2),
  phase: random(0, 2 * Math.PI),
  color: COLORS[index % COLORS.length],
});

/**
 * Draws small lights that rise slowly, and rests while nobody sees the page. Returns a function that ends it.
 *
 * It looks like Particles of React Bits, but that one uses WebGL shaders, which can slow down a cheap phone. A few dots
 * on a normal canvas are enough here.
 */
export const startParticles = (canvas) => {
  const context = canvas.getContext('2d');

  // Very old phones, and phones without free memory.
  if (!context) {
    return () => {};
  }
  const lights = Array.from({ length: MAX_LIGHTS }, createLight);
  let frame = 0;
  let timer;

  const draw = () => {
    const { innerWidth: width, innerHeight: height } = window;

    frame += 1;
    context.clearRect(0, 0, width, height);
    lights.slice(0, Math.ceil((width * height) / AREA_PER_LIGHT)).forEach((light) => {
      light.y = light.y < 0 ? 1 : light.y - light.speed / FRAMES_PER_SECOND;
      context.globalAlpha = 0.35 + 0.25 * Math.sin((frame / FRAMES_PER_SECOND) * light.twinkle + light.phase);
      context.fillStyle = light.color;
      context.beginPath();
      context.arc(light.x * width, light.y * height, light.radius, 0, 2 * Math.PI);
      context.fill();
    });
  };

  // A new size empties the canvas, so it is drawn again at once.
  const fit = () => {
    // The lights are soft, so the full resolution of a phone would be wasted work.
    const ratio = Math.min(window.devicePixelRatio || 1, 1.5);

    canvas.width = Math.round(window.innerWidth * ratio);
    canvas.height = Math.round(window.innerHeight * ratio);
    context.scale(ratio, ratio);
    draw();
  };

  const drawWhileVisible = () => {
    clearInterval(timer);
    if (!document.hidden) {
      timer = setInterval(draw, 1000 / FRAMES_PER_SECOND);
    }
  };

  fit();
  drawWhileVisible();
  window.addEventListener('resize', fit);
  document.addEventListener('visibilitychange', drawWhileVisible);

  return () => {
    clearInterval(timer);
    window.removeEventListener('resize', fit);
    document.removeEventListener('visibilitychange', drawWhileVisible);
  };
};
