import * as THREE from 'three';
import {
    clamp,
    computeCameraFrame,
    hashString,
    resolveMotionActors,
    type ResolvedActorState,
} from '@/render/motion/renderers/shared';
import type { MotionPlanData, MotionScene } from '@/render/motion/renderers/types';

interface Roblox3dCache {
    renderer: THREE.WebGLRenderer;
    canvas: HTMLCanvasElement;
    scene: THREE.Scene;
    camera: THREE.PerspectiveCamera;
}

let cached3d: Roblox3dCache | null = null;
let webglUnavailable = false;

const faceTextureCache = new Map<string, THREE.CanvasTexture>();

function getRoblox3dContext(w: number, h: number): Roblox3dCache | null {
    if (webglUnavailable || typeof document === 'undefined') {
        return null;
    }

    if (!cached3d) {
        try {
            const canvas = document.createElement('canvas');
            canvas.width = w;
            canvas.height = h;
            const renderer = new THREE.WebGLRenderer({
                canvas,
                antialias: true,
                alpha: false,
                preserveDrawingBuffer: true,
                powerPreference: 'high-performance',
            });
            renderer.shadowMap.enabled = true;
            renderer.shadowMap.type = THREE.PCFSoftShadowMap;
            renderer.toneMapping = THREE.ACESFilmicToneMapping;
            renderer.toneMappingExposure = 1.08;

            const scene = new THREE.Scene();
            const camera = new THREE.PerspectiveCamera(42, w / Math.max(1, h), 0.1, 80);
            cached3d = { renderer, canvas, scene, camera };
        } catch {
            webglUnavailable = true;
            return null;
        }
    }

    if (cached3d.canvas.width !== w || cached3d.canvas.height !== h) {
        cached3d.renderer.setSize(w, h, false);
        cached3d.camera.aspect = w / Math.max(1, h);
        cached3d.camera.updateProjectionMatrix();
    }

    return cached3d;
}

function getFaceTexture(expression: string, mouthStep: number, blink: boolean): THREE.CanvasTexture {
    const key = `${expression}_${mouthStep}_${blink ? 1 : 0}`;
    const hit = faceTextureCache.get(key);
    if (hit) {
        return hit;
    }

    const c = document.createElement('canvas');
    c.width = 128;
    c.height = 128;
    const g = c.getContext('2d')!;

    // Warm Roblox classic skin tone
    g.fillStyle = '#E8C39E';
    g.fillRect(0, 0, 128, 128);

    // Subtle soft bevel shading near edges
    const edge = g.createLinearGradient(0, 0, 128, 128);
    edge.addColorStop(0, 'rgba(255,255,255,0.12)');
    edge.addColorStop(1, 'rgba(15,23,42,0.14)');
    g.fillStyle = edge;
    g.fillRect(0, 0, 128, 128);

    // Eyes
    const eyeY = 58;
    const leftX = 44;
    const rightX = 84;
    if (blink && expression !== 'kaget') {
        g.strokeStyle = '#1E293B';
        g.lineWidth = 4;
        g.beginPath();
        g.moveTo(leftX - 8, eyeY);
        g.lineTo(leftX + 8, eyeY);
        g.moveTo(rightX - 8, eyeY);
        g.lineTo(rightX + 8, eyeY);
        g.stroke();
    } else if (expression === 'kaget') {
        // Wide startled Roblox eyes like reference
        g.fillStyle = '#FFFFFF';
        g.strokeStyle = '#0F172A';
        g.lineWidth = 2.5;
        for (const ex of [leftX, rightX]) {
            g.beginPath();
            g.arc(ex, eyeY, 10, 0, Math.PI * 2);
            g.fill();
            g.stroke();
            g.fillStyle = '#38BDF8';
            g.beginPath();
            g.arc(ex, eyeY, 4.8, 0, Math.PI * 2);
            g.fill();
            g.fillStyle = '#0F172A';
            g.beginPath();
            g.arc(ex, eyeY, 2.2, 0, Math.PI * 2);
            g.fill();
            g.fillStyle = '#FFFFFF';
        }
    } else {
        g.fillStyle = '#0F172A';
        for (const ex of [leftX, rightX]) {
            g.beginPath();
            g.ellipse(ex, eyeY, 5.2, 7.5, 0, 0, Math.PI * 2);
            g.fill();
            g.fillStyle = '#FFFFFF';
            g.beginPath();
            g.arc(ex - 1.5, eyeY - 2.5, 2, 0, Math.PI * 2);
            g.fill();
            g.fillStyle = '#0F172A';
        }
    }

    // Eyebrows
    g.strokeStyle = '#292524';
    g.lineWidth = 4;
    g.lineCap = 'round';
    g.beginPath();
    if (expression === 'marah') {
        g.moveTo(leftX - 10, 40);
        g.lineTo(leftX + 8, 46);
        g.moveTo(rightX + 10, 40);
        g.lineTo(rightX - 8, 46);
    } else if (expression === 'kaget' || expression === 'bingung') {
        g.moveTo(leftX - 8, 39);
        g.lineTo(leftX + 8, 36);
        g.moveTo(rightX - 8, 38);
        g.lineTo(rightX + 8, 41);
    } else {
        g.moveTo(leftX - 8, 42);
        g.lineTo(leftX + 8, 42);
        g.moveTo(rightX - 8, 42);
        g.lineTo(rightX + 8, 42);
    }
    g.stroke();

    // Mouth with talking oscillation
    const openPx = mouthStep === 2 ? 7 : mouthStep === 1 ? 4 : 0;
    g.fillStyle = '#0F172A';
    g.strokeStyle = '#0F172A';
    g.lineWidth = 3.5;
    if (expression === 'kaget' || openPx >= 4) {
        g.beginPath();
        g.ellipse(64, 84, openPx > 4 ? 7 : 4.5, Math.max(3, openPx), 0, 0, Math.PI * 2);
        g.fill();
    } else if (expression === 'senang') {
        g.beginPath();
        g.arc(64, 79, 11, 0.15 * Math.PI, 0.85 * Math.PI);
        g.stroke();
    } else if (expression === 'sedih' || expression === 'marah') {
        g.beginPath();
        g.arc(64, 92, 9, 1.18 * Math.PI, 1.82 * Math.PI);
        g.stroke();
    } else {
        g.beginPath();
        g.moveTo(57, 84);
        g.lineTo(71, 84);
        g.stroke();
    }

    const tex = new THREE.CanvasTexture(c);
    tex.colorSpace = THREE.SRGBColorSpace;
    tex.needsUpdate = true;

    if (faceTextureCache.size > 40) {
        faceTextureCache.clear();
    }
    faceTextureCache.set(key, tex);
    return tex;
}

function build3dR6Character(
    resolved: ResolvedActorState,
    t: number,
    isDarkMood: boolean,
    hasFlashlight: boolean,
    shirtHex: number,
    hairHex: number,
): THREE.Group {
    const { actor, dirSign } = resolved;
    const action = actor.action || 'berdiri';
    const expression = actor.expression || 'serius';
    const variant = actor.variant || 'dewasa';
    const isChild = variant.includes('anak');
    const isWoman = /wanita|perempuan|ibu|istri|gadis/.test(variant);

    const rig = new THREE.Group();
    const scaleFactor = (isChild ? 0.84 : 1.0) * clamp(actor.scale || 1, 0.72, 1.45);
    rig.scale.setScalar(scaleFactor);

    const skinMat = new THREE.MeshStandardMaterial({ color: 0xe8c39e, roughness: 0.65, metalness: 0.05 });
    const shirtMat = new THREE.MeshStandardMaterial({ color: shirtHex, roughness: 0.58, metalness: 0.08 });
    const collarMat = new THREE.MeshStandardMaterial({ color: 0x0f172a, roughness: 0.5 });
    const pantsMat = new THREE.MeshStandardMaterial({ color: 0x26354d, roughness: 0.7 });
    const shoeMat = new THREE.MeshStandardMaterial({ color: 0x64748b, roughness: 0.6 });
    const hairMat = new THREE.MeshStandardMaterial({ color: hairHex, roughness: 0.72 });
    const hairHighlightMat = new THREE.MeshStandardMaterial({ color: 0xc28d5b, roughness: 0.68 });

    const speed = action === 'berlari' ? 11.5 : action === 'berjalan' ? 6.8 : 2.6;
    const phase = t * speed;
    const stride =
        action === 'berlari'
            ? Math.sin(phase) * 0.65
            : action === 'berjalan'
              ? Math.sin(phase) * 0.42
              : 0;

    // Legs (hip pivot y = 0.85)
    const hipY = action === 'duduk' ? 0.62 : 0.86;
    const legGeo = new THREE.BoxGeometry(0.36, 0.76, 0.38);
    const shoeGeo = new THREE.BoxGeometry(0.38, 0.14, 0.42);

    const buildLeg = (xOff: number, rotX: number): THREE.Group => {
        const pivot = new THREE.Group();
        pivot.position.set(xOff, hipY, 0);
        const leg = new THREE.Mesh(legGeo, pantsMat);
        leg.position.y = -0.38;
        leg.castShadow = true;
        leg.receiveShadow = true;
        const shoe = new THREE.Mesh(shoeGeo, shoeMat);
        shoe.position.set(0, -0.78, 0.02);
        shoe.castShadow = true;
        pivot.add(leg, shoe);
        pivot.rotation.x = action === 'duduk' ? -1.35 : rotX;
        return pivot;
    };

    rig.add(buildLeg(-0.2, stride), buildLeg(0.2, -stride));

    // Torso
    const torsoGroup = new THREE.Group();
    torsoGroup.position.set(0, hipY + 0.46, 0);
    const bob =
        action === 'berjalan' || action === 'berlari'
            ? Math.abs(Math.sin(phase)) * 0.06
            : Math.sin(t * 2.4) * 0.015;
    torsoGroup.position.y += bob;

    const torso = new THREE.Mesh(new THREE.BoxGeometry(0.84, 0.92, 0.44), shirtMat);
    torso.castShadow = true;
    torso.receiveShadow = true;
    torsoGroup.add(torso);

    // Shirt collar & badge detail
    const collar = new THREE.Mesh(new THREE.BoxGeometry(0.46, 0.1, 0.46), collarMat);
    collar.position.set(0, 0.43, 0);
    torsoGroup.add(collar);
    const badge = new THREE.Mesh(
        new THREE.BoxGeometry(0.14, 0.14, 0.03),
        new THREE.MeshStandardMaterial({ color: 0x94a3b8, roughness: 0.4, metalness: 0.35 }),
    );
    badge.position.set(0.2, 0.18, 0.22);
    torsoGroup.add(badge);

    // Arms (shoulder pivot)
    const armGeo = new THREE.BoxGeometry(0.32, 0.66, 0.34);
    const handGeo = new THREE.BoxGeometry(0.3, 0.22, 0.32);

    const rightArmPivot = new THREE.Group();
    rightArmPivot.position.set(-0.6, 0.32, 0);
    const rightSleeve = new THREE.Mesh(armGeo, shirtMat);
    rightSleeve.position.y = -0.32;
    rightSleeve.castShadow = true;
    const rightHand = new THREE.Mesh(handGeo, skinMat);
    rightHand.position.y = -0.72;
    rightHand.castShadow = true;
    rightArmPivot.add(rightSleeve, rightHand);

    const leftArmPivot = new THREE.Group();
    leftArmPivot.position.set(0.6, 0.32, 0);
    const leftSleeve = new THREE.Mesh(armGeo, shirtMat);
    leftSleeve.position.y = -0.32;
    leftSleeve.castShadow = true;
    const leftHand = new THREE.Mesh(handGeo, skinMat);
    leftHand.position.y = -0.72;
    leftHand.castShadow = true;
    leftArmPivot.add(leftSleeve, leftHand);

    if (hasFlashlight) {
        // Hold glowing flashlight straight forward/upward into camera-viewable cone!
        rightArmPivot.rotation.x = -1.35 + Math.sin(t * 2.8) * 0.08;
        rightArmPivot.rotation.z = -0.18;

        const torchBody = new THREE.Mesh(
            new THREE.CylinderGeometry(0.08, 0.06, 0.42, 12),
            new THREE.MeshStandardMaterial({ color: 0x334155, metalness: 0.65, roughness: 0.3 }),
        );
        torchBody.rotation.x = Math.PI / 2;
        torchBody.position.set(0, -0.76, 0.18);
        rightArmPivot.add(torchBody);

        const lens = new THREE.Mesh(
            new THREE.CylinderGeometry(0.095, 0.095, 0.04, 16),
            new THREE.MeshBasicMaterial({ color: 0xffffff }),
        );
        lens.rotation.x = Math.PI / 2;
        lens.position.set(0, -0.76, 0.4);
        rightArmPivot.add(lens);

        // Volumetric soft flashlight beam cone
        const coneGeo = new THREE.ConeGeometry(0.95, 3.6, 20, 1, true);
        const coneMat = new THREE.MeshBasicMaterial({
            color: 0xe2e8f0,
            transparent: true,
            opacity: 0.13,
            depthWrite: false,
            side: THREE.DoubleSide,
            blending: THREE.AdditiveBlending,
        });
        const cone = new THREE.Mesh(coneGeo, coneMat);
        cone.rotation.x = -Math.PI / 2;
        cone.position.set(0, -0.76, 2.2);
        rightArmPivot.add(cone);

        // Real Three.js SpotLight mounted in flashlight
        const spot = new THREE.SpotLight(0xfef9c3, 18, 12, Math.PI / 4.8, 0.55, 1.4);
        spot.position.set(0, -0.76, 0.42);
        spot.castShadow = true;
        spot.shadow.mapSize.set(512, 512);
        const target = new THREE.Object3D();
        target.position.set(0.25, -0.6, 4.2);
        rightArmPivot.add(spot, target);
        spot.target = target;

        leftArmPivot.rotation.x = -stride * 0.4 + 0.12;
    } else if (action === 'melambai') {
        rightArmPivot.rotation.z = -2.35 + Math.sin(t * 7.5) * 0.38;
        leftArmPivot.rotation.x = 0.1;
    } else if (action === 'menunjuk') {
        rightArmPivot.rotation.x = -1.25;
        leftArmPivot.rotation.x = 0.15;
    } else if (action === 'berpikir') {
        rightArmPivot.rotation.x = -1.85;
        rightArmPivot.rotation.z = 0.45;
        leftArmPivot.rotation.x = 0.2;
    } else {
        rightArmPivot.rotation.x = -stride * 0.85;
        leftArmPivot.rotation.x = stride * 0.85;
    }

    torsoGroup.add(rightArmPivot, leftArmPivot);

    // Head with expression & lip-sync canvas texture
    const headGroup = new THREE.Group();
    headGroup.position.set(0, 0.8, 0);
    headGroup.rotation.y = dirSign * 0.12 + Math.sin(t * 1.4) * 0.08;
    headGroup.rotation.z = action === 'berpikir' ? 0.1 : 0;

    const blink = t % 3.1 > 2.94;
    const talkCycle = Math.sin(t * 14) + Math.sin(t * 21);
    const mouthStep = talkCycle > 0.6 ? 2 : talkCycle > -0.2 ? 1 : 0;
    const faceTex = getFaceTexture(expression, mouthStep, blink);
    const headMats = [
        skinMat, // +x
        skinMat, // -x
        skinMat, // +y
        skinMat, // -y
        new THREE.MeshStandardMaterial({ map: faceTex, roughness: 0.55 }), // +z face
        skinMat, // -z
    ];
    const head = new THREE.Mesh(new THREE.BoxGeometry(0.62, 0.58, 0.58), headMats);
    head.castShadow = true;
    headGroup.add(head);

    // Layered 3D blocky Roblox hair tufts (matches reference multi-tone bangs)
    const hairTop = new THREE.Mesh(new THREE.BoxGeometry(0.68, 0.2, 0.64), hairMat);
    hairTop.position.set(0, 0.31, -0.02);
    hairTop.castShadow = true;
    const hairBack = new THREE.Mesh(
        new THREE.BoxGeometry(0.68, isWoman ? 0.72 : 0.46, 0.22),
        hairMat,
    );
    hairBack.position.set(0, isWoman ? -0.04 : 0.08, -0.24);
    hairBack.castShadow = true;
    const bangsL = new THREE.Mesh(new THREE.BoxGeometry(0.28, 0.18, 0.24), hairMat);
    bangsL.position.set(-0.17, 0.23, 0.24);
    const bangsR = new THREE.Mesh(new THREE.BoxGeometry(0.28, 0.2, 0.24), isDarkMood ? hairHighlightMat : hairMat);
    bangsR.position.set(0.15, 0.22, 0.25);
    headGroup.add(hairTop, hairBack, bangsL, bangsR);

    torsoGroup.add(headGroup);
    rig.add(torsoGroup);

    // Slight body yaw toward story blocking
    rig.rotation.y = dirSign * 0.18;

    return rig;
}

function build3dEnvironment(preset: string, variant: number, isDarkMood: boolean): THREE.Group {
    const env = new THREE.Group();

    const isInterior =
        preset === 'ruang_tamu' ||
        preset === 'kantor' ||
        preset === 'kelas' ||
        preset === 'studio_minimal' ||
        isDarkMood;

    if (isInterior) {
        // Wooden floorboards
        const floorMat = new THREE.MeshStandardMaterial({
            color: isDarkMood ? 0x1e1815 : 0x8b6b4a,
            roughness: 0.78,
        });
        const floor = new THREE.Mesh(new THREE.PlaneGeometry(18, 18), floorMat);
        floor.rotation.x = -Math.PI / 2;
        floor.receiveShadow = true;
        env.add(floor);

        // Floor rug beneath actor
        const rug = new THREE.Mesh(
            new THREE.BoxGeometry(2.6, 0.025, 2.0),
            new THREE.MeshStandardMaterial({ color: isDarkMood ? 0x5c5346 : 0xb45309, roughness: 0.92 }),
        );
        rug.position.set(0.2, 0.012, 0.4);
        rug.receiveShadow = true;
        env.add(rug);

        // Back & side walls
        const wallColor = isDarkMood ? 0x242834 : variant === 2 ? 0xdbeafe : 0xe2e8f0;
        const wallMat = new THREE.MeshStandardMaterial({ color: wallColor, roughness: 0.85 });
        const backWall = new THREE.Mesh(new THREE.BoxGeometry(16, 9, 0.4), wallMat);
        backWall.position.set(0, 4.5, -2.2);
        backWall.receiveShadow = true;
        env.add(backWall);

        // Side counter/wainscoting shelf on right like reference
        const shelf = new THREE.Mesh(
            new THREE.BoxGeometry(1.4, 2.2, 3.2),
            new THREE.MeshStandardMaterial({ color: isDarkMood ? 0x333b4a : 0x64748b, roughness: 0.7 }),
        );
        shelf.position.set(2.4, 1.1, -0.6);
        shelf.castShadow = true;
        shelf.receiveShadow = true;
        env.add(shelf);

        // Iconic dark-blue 3D doorway behind character (inspired by reference image!)
        const doorFrame = new THREE.Mesh(
            new THREE.BoxGeometry(2.6, 4.5, 0.25),
            new THREE.MeshStandardMaterial({ color: isDarkMood ? 0x0f172a : 0x334155, roughness: 0.6 }),
        );
        doorFrame.position.set(-0.2, 2.25, -1.98);
        const doorLeaf = new THREE.Mesh(
            new THREE.BoxGeometry(2.2, 4.2, 0.22),
            new THREE.MeshStandardMaterial({ color: isDarkMood ? 0x0b2545 : 0x1e40af, roughness: 0.55 }),
        );
        doorLeaf.position.set(-0.2, 2.1, -1.9);
        doorLeaf.receiveShadow = true;
        const knob = new THREE.Mesh(
            new THREE.SphereGeometry(0.08, 10, 10),
            new THREE.MeshStandardMaterial({ color: 0xfacc15, metalness: 0.8, roughness: 0.25 }),
        );
        knob.position.set(0.68, 2.0, -1.76);
        env.add(doorFrame, doorLeaf, knob);
    } else {
        // Outdoor stylized voxel park/forest
        const grass = new THREE.Mesh(
            new THREE.PlaneGeometry(24, 24),
            new THREE.MeshStandardMaterial({ color: variant === 2 ? 0x22c55e : 0x4ade80, roughness: 0.9 }),
        );
        grass.rotation.x = -Math.PI / 2;
        grass.receiveShadow = true;
        env.add(grass);

        const trunkMat = new THREE.MeshStandardMaterial({ color: 0x78350f, roughness: 0.85 });
        const leafMat = new THREE.MeshStandardMaterial({ color: 0x15803d, roughness: 0.78 });
        for (const [tx, tz] of [
            [-2.5, -2.8],
            [2.4, -3.2],
            [-3.8, -5.0],
        ]) {
            const trunk = new THREE.Mesh(new THREE.BoxGeometry(0.45, 2.0, 0.45), trunkMat);
            trunk.position.set(tx, 1.0, tz);
            trunk.castShadow = true;
            const crown = new THREE.Mesh(new THREE.BoxGeometry(1.7, 1.8, 1.7), leafMat);
            crown.position.set(tx, 2.6, tz);
            crown.castShadow = true;
            env.add(trunk, crown);
        }
    }

    return env;
}

export function renderRoblox3dToCanvas(
    targetCtx: CanvasRenderingContext2D,
    t: number,
    scene: MotionScene,
    plan: MotionPlanData,
    w: number,
    h: number,
): boolean {
    const ctx3d = getRoblox3dContext(w, h);
    if (!ctx3d) {
        return false;
    }

    const { camZoom, camPanX, camPanY, followCam, sceneIdx } = computeCameraFrame(scene, plan, t, w, h, 1);
    const preset = scene.background?.preset ?? 'ruang_tamu';
    const text = (scene.narration || scene.title_big || '').toLowerCase();
    const isDarkMood =
        preset === 'langit_malam' ||
        preset === 'gua_purba' ||
        /misteri|gelap|hantu|malam|hilang|takut|seram|kamar|pintu|koridor|senter/.test(text);

    ctx3d.scene.clear();

    // Background + depth fog
    const bgHex = isDarkMood ? 0x0b0e17 : preset === 'taman' || preset === 'hutan' ? 0x93c5fd : 0xdbeafe;
    ctx3d.scene.background = new THREE.Color(bgHex);
    ctx3d.scene.fog = new THREE.FogExp2(bgHex, isDarkMood ? 0.085 : 0.025);

    // Three-point + mood lighting
    const ambient = new THREE.AmbientLight(isDarkMood ? 0x475569 : 0xffffff, isDarkMood ? 0.55 : 0.95);
    ctx3d.scene.add(ambient);

    const keyLight = new THREE.DirectionalLight(isDarkMood ? 0x93c5fd : 0xfff7ed, isDarkMood ? 0.75 : 1.45);
    keyLight.position.set(2.5, 5.5, 4.0);
    keyLight.castShadow = true;
    keyLight.shadow.mapSize.set(1024, 1024);
    ctx3d.scene.add(keyLight);

    if (isDarkMood) {
        const rim = new THREE.PointLight(0x38bdf8, 3.2, 8);
        rim.position.set(-2.0, 2.8, -1.0);
        ctx3d.scene.add(rim);
    }

    const env = build3dEnvironment(preset, scene.background?.variant ?? ((sceneIdx % 3) + 1), isDarkMood);
    ctx3d.scene.add(env);

    const actors = resolveMotionActors(scene, plan, sceneIdx);
    const storySeed = hashString(plan.scenes?.[0]?.narration || scene.id);
    const shirtPalette = [0x3b5978, 0x2563eb, 0xdc2626, 0x059669, 0xd97706];
    const hairPalette = [0x1c1917, 0x451a03, 0x292524, 0x78350f];

    let leadX = 0;
    actors.forEach((resolved, idx) => {
        const hasFlashlight =
            idx === 0 && (isDarkMood || /senter|cari|misteri|gelap/.test(text));
        const shirtHex = shirtPalette[(storySeed + idx) % shirtPalette.length];
        const hairHex = hairPalette[(storySeed + idx) % hairPalette.length];
        const rig = build3dR6Character(resolved, t, isDarkMood, hasFlashlight, shirtHex, hairHex);

        // Map normalized [0.2..0.8] -> world X [-1.35..1.35]
        let wx = ((resolved.actor.pos?.[0] ?? 0.5) - 0.5) * 2.8;
        const action = resolved.actor.action || 'berdiri';
        const durSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
        const prog = clamp(t / durSec, 0, 1);
        if (!followCam && (action === 'berjalan' || action === 'berlari')) {
            const span = action === 'berlari' ? 1.5 : 0.9;
            wx = clamp(wx - resolved.dirSign * span * 0.4 + resolved.dirSign * span * prog, -1.5, 1.5);
        }
        rig.position.set(wx, 0, idx === 0 ? 0.35 : -0.25);
        if (idx === 0) {
            leadX = wx;
        }
        ctx3d.scene.add(rig);
    });

    // Cinematic 3D PerspectiveCamera framing
    const isPortrait = h > w;
    ctx3d.camera.fov = isPortrait ? 48 : 36;
    ctx3d.camera.updateProjectionMatrix();

    const baseDist = isPortrait ? 5.65 : 4.55;
    const camZ = baseDist / Math.max(0.85, camZoom);
    const camX = (followCam ? leadX * 0.65 : leadX * 0.2) + (camPanX / Math.max(1, w)) * 3.0;
    const camY = (isPortrait ? 2.15 : 1.85) + (camPanY / Math.max(1, h)) * 1.4;
    ctx3d.camera.position.set(camX, camY, camZ);
    ctx3d.camera.lookAt(leadX * 0.4, 1.55, 0);

    ctx3d.renderer.render(ctx3d.scene, ctx3d.camera);

    targetCtx.save();
    targetCtx.drawImage(ctx3d.canvas, 0, 0, w, h);
    targetCtx.restore();

    return true;
}
