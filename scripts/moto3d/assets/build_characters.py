"""
Builds the neutral rigged characters of the moto3d asset store, headless, inside a portable Blender with the MPFB
extension installed and the MakeHuman CC0 system assets unpacked into MPFB's user data folder (build_characters.sh
does all of that from the files and sha256 sums of characters.build.json).

    blender -b --python build_characters.py -- <characters.build.json> <MPFB user data folder> <output folder>

For every character of the config: an MPFB human with the macro values of the config, the game_engine skeleton
(53 bones, fingers included), low-poly eyes and the CC0 clothes of the config fitted and weighted by MPFB; shape keys
baked; helper geometry and the body under the clothes removed; the body split into body / hand_l / hand_r by the
hand and finger weights (the same weights on both sides of a seam), one plain material per part (no texture, no face
detail); exported as GLB (metres, +Y up, the person facing +Z, rest pose = bind pose, no animation, no morph target)
with a rig file beside it: bone parents, rest heads and tails in GLB coordinates, height, feet, parts, sources.
Nothing random: the same inputs give the same files.
"""

import bpy
import bmesh
import hashlib
import json
import math
import numpy
import os
import sys

from bl_ext.user_default.mpfb.services.humanservice import HumanService
from bl_ext.user_default.mpfb.services.locationservice import LocationService
from bl_ext.user_default.mpfb.services.targetservice import TargetService

FINGERS = ("thumb", "index", "middle", "ring", "pinky")

PART_ROLES = {"body": "skin", "hand_l": "skin", "hand_r": "skin", "eyes": "eyes", "clothes": "clothes", "shoes": "shoes",
              "hair": "hair", "eyebrows": "eyebrows", "eyelashes": "eyelashes"}

# MPFB asset types of the head extras a textured build may add (config "head": {part: mhclo}).
HEAD_ASSET_TYPES = {"hair": "Hair", "eyebrows": "Eyebrows", "eyelashes": "Eyelashes"}

# Parts whose texture alpha cuts the shape (hair cards, brows, lashes): the runtime draws them alpha-tested, both sides.
ALPHA_PARTS = ("hair", "eyebrows", "eyelashes")

CALIBRATION = (
    ("shoulder_half_width", ("torso/measure-shoulder-dist",)),
    ("upper_arm", ("arms/measure-upperarm-length",)),
    ("lower_arm", ("arms/measure-lowerarm-length",)),
    ("thigh", ("legs/measure-upperleg-height",)),
    ("shin", ("legs/measure-lowerleg-height",)),
    ("shoulder_above_hip", ("torso/torso-scale-vert",)),
    ("top_above_shoulder", ("neck/measure-neck-height",)),
    ("hand_length", ("hands/l-hand-scale", "hands/r-hand-scale")),
)


def arguments():
    """Returns (config path, MPFB user data folder, output folder) from the arguments after "--"."""
    argv = sys.argv[sys.argv.index("--") + 1:] if "--" in sys.argv else []
    if len(argv) != 3:
        raise SystemExit("usage: blender -b --python build_characters.py -- <config.json> <mpfb user data> <output folder>")
    return argv[0], argv[1], argv[2]


def to_gltf(vector):
    """Blender (Z up, the person facing -Y) to GLB coordinates (Y up, the person facing +Z), rounded to 1e-6 m."""
    return [round(vector.x, 6), round(vector.z, 6), round(-vector.y, 6)]


def srgb_to_linear(hex_colour):
    """Linear RGBA of an sRGB hex colour (#rrggbb)."""
    values = [int(hex_colour[i:i + 2], 16) / 255.0 for i in (1, 3, 5)]
    linear = [v / 12.92 if v <= 0.04045 else ((v + 0.055) / 1.055) ** 2.4 for v in values]
    return (linear[0], linear[1], linear[2], 1.0)


def shape_name(target, end):
    """Shape key name of one end (incr / decr) of a calibration target."""
    return "moto3d_" + target.replace("/", "_") + "_" + end


def load_calibration_targets(body, targets_dir):
    """Loads both ends of every calibration target as shape keys of weight 0."""
    for _, targets in CALIBRATION:
        for target in targets:
            for end in ("incr", "decr"):
                TargetService.load_target(body, os.path.join(targets_dir, target + "-" + end + ".target.gz"),
                                          weight=0.0, name=shape_name(target, end))


def set_calibration(body, weights):
    """Puts a weight in -1..1 on the targets of every calibration measure (positive: their incr end, negative: their
    decr end; the left and right target of a measure get the same weight)."""
    keys = body.data.shape_keys.key_blocks
    for (_, targets), weight in zip(CALIBRATION, weights):
        for target in targets:
            keys[shape_name(target, "incr")].value = max(weight, 0.0)
            keys[shape_name(target, "decr")].value = max(-weight, 0.0)


def body_heights(body):
    """Lowest and highest point of the "body" vertices with the shape keys mixed (no modifier)."""
    keys = body.data.shape_keys.key_blocks
    count = len(body.data.vertices)
    basis = numpy.empty(count * 3)
    keys[0].data.foreach_get("co", basis)
    mixed = basis.copy()
    other = numpy.empty(count * 3)
    for key in keys[1:]:
        if key.value != 0.0 and not key.mute:
            key.data.foreach_get("co", other)
            mixed += key.value * (other - basis)
    group = body.vertex_groups["body"].index
    members = [vert.index for vert in body.data.vertices if any(item.group == group and item.weight > 0.0 for item in vert.groups)]
    heights = mixed.reshape(count, 3)[members, 2] + body.matrix_world.translation.z
    return float(heights.min()), float(heights.max())


def convention_measures(body, rig_name, convention):
    """Fits the rig to the body as it is now and returns (the height of the internal convention, the measures of the
    calibration in metres): the height is the one whose ankle height and top of head are those of the convention."""
    rig = HumanService.add_builtin_rig(body, rig_name, import_weights=False)
    world = rig.matrix_world
    bones = rig.data.bones
    head = {bone.name: world @ bone.head_local for bone in bones}
    tail = {bone.name: world @ bone.tail_local for bone in bones}
    bottom, top = body_heights(body)
    hip_z = (head["thigh_l"].z + head["thigh_r"].z) / 2.0
    height = (top - head["foot_l"].z) / (1.0 - convention["ankle_height"])
    values = {
        "shoulder_half_width": head["upperarm_l"].x,
        "upper_arm": (head["lowerarm_l"] - head["upperarm_l"]).length,
        "lower_arm": (head["hand_l"] - head["lowerarm_l"]).length,
        "thigh": (head["calf_l"] - head["thigh_l"]).length,
        "shin": (head["foot_l"] - head["calf_l"]).length,
        "shoulder_above_hip": head["upperarm_l"].z - hip_z,
        "top_above_shoulder": top - head["upperarm_l"].z,
        "hand_length": (tail["middle_03_l"] - head["hand_l"]).length,
    }
    data = rig.data
    bpy.data.objects.remove(rig, do_unlink=True)
    bpy.data.armatures.remove(data)
    body.location = (0.0, 0.0, 0.0)
    return height, values


def calibration_residuals(body, rig_name, convention, weights, height):
    """Measure minus convention x height (metres) of every calibration measure at the given target weights."""
    set_calibration(body, weights)
    measured, values = convention_measures(body, rig_name, convention)
    return numpy.array([values[key] - convention[key] * height for key, _ in CALIBRATION]), measured, values


def calibrate(body, config):
    """Fits the limb, shoulder, torso and neck targets so that the rig has the proportions of the internal humanoid
    convention (character-rig.js characterDimensions) at the convention height of the uncalibrated body: Newton steps
    on a finite-difference Jacobian (step 0.2), weights kept in -1..1 (a measure out of that range keeps its residual,
    reported). Deterministic."""
    convention = config["convention"]
    weights = numpy.zeros(len(CALIBRATION))
    set_calibration(body, weights)
    goal, _ = convention_measures(body, config["rig"], convention)
    for _ in range(3):
        residual, _, _ = calibration_residuals(body, config["rig"], convention, weights, goal)
        jacobian = numpy.zeros((len(CALIBRATION), len(CALIBRATION)))
        for column in range(len(CALIBRATION)):
            probe = weights.copy()
            step = 0.2 if probe[column] <= 0.8 else -0.2
            probe[column] += step
            moved, _, _ = calibration_residuals(body, config["rig"], convention, probe, goal)
            jacobian[:, column] = (moved - residual) / step
        weights = numpy.clip(weights + numpy.linalg.solve(jacobian, -residual), -1.0, 1.0)
    residual, height, values = calibration_residuals(body, config["rig"], convention, weights, goal)
    residual = numpy.array([values[key] - convention[key] * height for key, _ in CALIBRATION])
    return {
        "weights": {key: {"targets": list(targets), "weight": round(float(weight), 6)} for (key, targets), weight in zip(CALIBRATION, weights)},
        "height_m": round(height, 6),
        "measures_m": {key: round(float(values[key]), 6) for key, _ in CALIBRATION},
        "residual_m": {key: round(float(value), 6) for (key, _), value in zip(CALIBRATION, residual)},
    }


def ground(body):
    """Moves the body so that its lowest "body" vertex (the bare sole) is on Z = 0."""
    bottom, _ = body_heights(body)
    bpy.ops.object.select_all(action="DESELECT")
    body.select_set(True)
    bpy.context.view_layer.objects.active = body
    body.location = (0.0, 0.0, -bottom)
    bpy.ops.object.transform_apply(location=True, rotation=False, scale=False)


def clear_scene():
    """Removes every object and every mesh, armature, material and image of the file."""
    for obj in list(bpy.data.objects):
        bpy.data.objects.remove(obj, do_unlink=True)
    for collection in (bpy.data.meshes, bpy.data.armatures, bpy.data.materials, bpy.data.images):
        for block in list(collection):
            collection.remove(block)


def bake_shape_keys(obj):
    """Bakes the shape keys of a mesh into its vertices."""
    if obj.type == "MESH" and obj.data.shape_keys is not None:
        TargetService.bake_targets(obj)


def drop_modifiers(obj):
    """Keeps only the armature modifier of a mesh."""
    for modifier in list(obj.modifiers):
        if modifier.type != "ARMATURE":
            obj.modifiers.remove(modifier)


def fit_soles(rig, meshes, convention):
    """Brings the sole (lowest point of every mesh, the shoes) to the convention ankle height under the ankle: every
    vertex and every bone end below the ankle is moved toward the ankle height by the same factor (a smooth map of
    height, the same for all meshes and bones, so layers keep their order and nothing tears when the foot turns).
    Returns the factor."""
    world = rig.matrix_world
    ankle = (world @ rig.data.bones["foot_l"].head_local).z
    top = max((obj.matrix_world @ vert.co).z for obj in meshes[:2] for vert in obj.data.vertices)
    sole = min((obj.matrix_world @ vert.co).z for obj in meshes for vert in obj.data.vertices)
    height = (top - ankle) / (1.0 - convention["ankle_height"])
    factor = convention["ankle_height"] * height / (ankle - sole)
    for obj in meshes:
        for vert in obj.data.vertices:
            if vert.co.z < ankle:
                vert.co.z = ankle - (ankle - vert.co.z) * factor
        obj.data.update()
    bpy.ops.object.select_all(action="DESELECT")
    rig.select_set(True)
    bpy.context.view_layer.objects.active = rig
    bpy.ops.object.mode_set(mode="EDIT")
    for bone in rig.data.edit_bones:
        for end in (bone.head, bone.tail):
            if end.z < ankle - 1e-9:
                end.z = ankle - (ankle - end.z) * factor
    bpy.ops.object.mode_set(mode="OBJECT")
    return factor


HIP_GROUPS = ("pelvis", "spine_01", "thigh_l", "thigh_r")

TUCK_ABOVE_HEM_M = 0.012

TUCK_CLEARANCE_M = 0.004


def leg_axis(rig, side, z):
    """Horizontal point (x, y) of the line ankle-knee of one leg at height z."""
    world = rig.matrix_world
    ankle = world @ rig.data.bones["foot_" + side].head_local
    knee = world @ rig.data.bones["calf_" + side].head_local
    t = (z - ankle.z) / (knee.z - ankle.z)
    return ankle.x + (knee.x - ankle.x) * t, ankle.y + (knee.y - ankle.y) * t


def tuck_shoes(shoes, clothes, rig):
    """Puts the shoes under the trousers: on each leg, the faces of the shoe mesh (shoe and sock) above the trouser hem
    plus TUCK_ABOVE_HEM_M are removed (that sock is inside the trouser leg), then every trouser vertex from the hem up to
    3 cm above the cut that lies within TUCK_CLEARANCE_M of the shoe left there (same 5 mm height band, same 22.5 degree
    sector around the leg, or a neighbour) is moved out from the leg until it clears it. Returns per leg the hem height,
    the faces removed and the trouser vertices moved."""
    world = rig.matrix_world
    knee = min((world @ rig.data.bones[name].head_local).z for name in ("calf_l", "calf_r"))
    report = {}
    for side, sign in (("l", 1.0), ("r", -1.0)):
        legs = [vert for vert in clothes.data.vertices if sign * vert.co.x > 0.03 and vert.co.z < knee]
        if not legs:
            continue
        hem = min(vert.co.z for vert in legs)
        cut = hem + TUCK_ABOVE_HEM_M
        mesh = bmesh.new()
        mesh.from_mesh(shoes.data)
        doomed = [face for face in mesh.faces if all(sign * v.co.x > 0.0 and v.co.z > cut for v in face.verts)]
        bmesh.ops.delete(mesh, geom=doomed, context="FACES_ONLY")
        loose = [vert for vert in mesh.verts if len(vert.link_faces) == 0]
        bmesh.ops.delete(mesh, geom=loose, context="VERTS")
        mesh.to_mesh(shoes.data)
        mesh.free()
        shoes.data.update()
        sector = math.pi / 8.0
        reach = {}
        for vert in shoes.data.vertices:
            if sign * vert.co.x <= 0.0 or vert.co.z < hem - 0.03:
                continue
            ax, ay = leg_axis(rig, side, vert.co.z)
            key = (int(math.floor(vert.co.z / 0.005)), int(math.floor(math.atan2(vert.co.y - ay, vert.co.x - ax) / sector)))
            reach[key] = max(reach.get(key, 0.0), math.hypot(vert.co.x - ax, vert.co.y - ay))
        moved = 0
        for vert in legs:
            if vert.co.z > cut + 0.03:
                continue
            ax, ay = leg_axis(rig, side, vert.co.z)
            dx, dy = vert.co.x - ax, vert.co.y - ay
            radius = math.hypot(dx, dy)
            if radius < 1e-6:
                continue
            band = int(math.floor(vert.co.z / 0.005))
            turn = int(math.floor(math.atan2(dy, dx) / sector))
            needed = max([reach.get((band + i, turn + j), 0.0) for i in (-1, 0, 1) for j in (-1, 0, 1)] + [0.0])
            if needed > 0.0 and radius < needed + TUCK_CLEARANCE_M:
                factor = (needed + TUCK_CLEARANCE_M) / radius
                vert.co.x = ax + dx * factor
                vert.co.y = ay + dy * factor
                moved += 1
        clothes.data.update()
        report[side] = {"hem_m": round(hem, 6), "faces_removed": len(doomed), "trouser_vertices_moved": moved}
    return report


def smooth_hip_weights(obj, rig, rounds=40, rate=0.5):
    """Smooths, over the mesh, the weights of the pelvis, lower spine and thighs of the vertices between the knees and
    the waist (Jacobi rounds, each vertex moving `rate` toward the mean of its neighbours; the other groups of a vertex
    are kept and the hip groups keep their sum), so a seam between the legs is shared by both thighs and the pelvis
    instead of hanging on one thigh and tearing when the legs part."""
    world = rig.matrix_world
    knee = min((world @ rig.data.bones[name].head_local).z for name in ("calf_l", "calf_r"))
    waist = (world @ rig.data.bones["spine_02"].head_local).z
    groups = [obj.vertex_groups[name].index for name in HIP_GROUPS if name in obj.vertex_groups]
    if len(groups) < 2:
        return 0
    mesh = bmesh.new()
    mesh.from_mesh(obj.data)
    deform = mesh.verts.layers.deform.verify()
    mesh.verts.ensure_lookup_table()
    region = [vert for vert in mesh.verts if knee <= vert.co.z <= waist and any(vert[deform].get(g, 0.0) > 0.0 for g in groups)]
    weights = {vert.index: [vert[deform].get(g, 0.0) for g in groups] for vert in mesh.verts}
    for _ in range(rounds):
        moved = {}
        for vert in region:
            near = [edge.other_vert(vert).index for edge in vert.link_edges]
            if not near:
                continue
            mean = [sum(weights[n][k] for n in near) / len(near) for k in range(len(groups))]
            own = weights[vert.index]
            total = sum(own)
            mixed = [(1.0 - rate) * own[k] + rate * mean[k] for k in range(len(groups))]
            scale = total / sum(mixed) if sum(mixed) > 0.0 else 0.0
            moved[vert.index] = [value * scale for value in mixed]
        weights.update(moved)
    for vert in region:
        for k, group in enumerate(groups):
            value = weights[vert.index][k]
            if value > 1e-6:
                vert[deform][group] = value
            elif group in vert[deform]:
                del vert[deform][group]
    mesh.to_mesh(obj.data)
    mesh.free()
    obj.data.update()
    return len(region)


def remove_hidden_body(body):
    """Deletes the vertices of the base mesh outside the "body" group (helpers) and those the clothes delete."""
    body_group = body.vertex_groups["body"].index
    delete_groups = [group.index for group in body.vertex_groups if group.name.startswith("Delete.")]
    mesh = bmesh.new()
    mesh.from_mesh(body.data)
    deform = mesh.verts.layers.deform.verify()
    doomed = [vert for vert in mesh.verts
              if vert[deform].get(body_group, 0.0) <= 0.0 or any(vert[deform].get(index, 0.0) > 0.5 for index in delete_groups)]
    bmesh.ops.delete(mesh, geom=doomed, context="VERTS")
    mesh.to_mesh(body.data)
    mesh.free()
    body.data.update()


def hand_groups(obj, side):
    """Vertex group indices of the hand bone and the finger bones of one side."""
    names = ["hand_" + side] + ["%s_%02d_%s" % (finger, joint, side) for finger in FINGERS for joint in (1, 2, 3)]
    return [obj.vertex_groups[name].index for name in names if name in obj.vertex_groups]


def face_part(face, deform, groups):
    """Mean weight, over the vertices of a face, of the hand and finger bones of each side."""
    out = {}
    for side, indices in groups.items():
        total = 0.0
        for vert in face.verts:
            total += sum(vert[deform].get(index, 0.0) for index in indices)
        out[side] = total / len(face.verts)
    return out


def keep_faces(obj, keep):
    """Deletes the faces of a mesh for which keep(face, deform) is false, then the loose vertices."""
    mesh = bmesh.new()
    mesh.from_mesh(obj.data)
    deform = mesh.verts.layers.deform.verify()
    doomed = [face for face in mesh.faces if not keep(face, deform)]
    bmesh.ops.delete(mesh, geom=doomed, context="FACES_ONLY")
    loose = [vert for vert in mesh.verts if len(vert.link_faces) == 0]
    bmesh.ops.delete(mesh, geom=loose, context="VERTS")
    mesh.to_mesh(obj.data)
    mesh.free()
    obj.data.update()


def split_hands(body, character_id):
    """Splits the body mesh into body, hand_l and hand_r: a face whose vertices weigh 0.5 or more (mean) on the hand
    and finger bones of a side belongs to that hand."""
    groups = {"l": hand_groups(body, "l"), "r": hand_groups(body, "r")}
    hands = {}
    for side in ("l", "r"):
        copy = body.copy()
        copy.data = body.data.copy()
        copy.name = copy.data.name = "%s.hand_%s" % (character_id, side)
        bpy.context.collection.objects.link(copy)
        keep_faces(copy, lambda face, deform, s=side: face_part(face, deform, groups)[s] >= 0.5)
        hands[side] = copy
    keep_faces(body, lambda face, deform: max(face_part(face, deform, groups).values()) < 0.5)
    return hands


def plain_material(name, role, hex_colour):
    """A Principled material with one base colour and the role the runtime recolours it by."""
    material = bpy.data.materials.new(name)
    material.use_nodes = True
    shader = material.node_tree.nodes.get("Principled BSDF")
    shader.inputs["Base Color"].default_value = srgb_to_linear(hex_colour)
    shader.inputs["Roughness"].default_value = 0.8
    shader.inputs["Metallic"].default_value = 0.0
    material["moto3d_role"] = role
    return material


def material_for(character_id, role, colours, cache):
    """One material per role and character (shared by the parts of that role)."""
    key = (character_id, role)
    if key not in cache:
        cache[key] = plain_material("%s.%s" % (character_id, role), role, colours[role])
    return cache[key]


def mhmat_textures(mhmat_path):
    """The diffuse and normal map files a MakeHuman material names, as absolute paths (None when it names none)."""
    found = {"diffuse": None, "normal": None}
    folder = os.path.dirname(os.path.abspath(mhmat_path))
    with open(mhmat_path, "r", encoding="utf-8") as handle:
        for line in handle:
            words = line.strip().split(None, 1)
            if len(words) != 2:
                continue
            key = {"diffuseTexture": "diffuse", "normalmapTexture": "normal"}.get(words[0])
            if key is not None:
                path = os.path.join(folder, words[1].strip())
                if not os.path.isfile(path):
                    raise SystemExit("texture %s of %s is missing" % (words[1], mhmat_path))
                found[key] = path
    if found["diffuse"] is None:
        raise SystemExit("material %s names no diffuse texture" % mhmat_path)
    return found


def mhclo_material(mhclo_path):
    """The absolute path of the material (.mhmat) an .mhclo file names."""
    with open(mhclo_path, "r", encoding="utf-8") as handle:
        for line in handle:
            words = line.strip().split(None, 1)
            if len(words) == 2 and words[0] == "material":
                return os.path.join(os.path.dirname(os.path.abspath(mhclo_path)), words[1].strip())
    raise SystemExit("%s names no material" % mhclo_path)


def texture_image(path, max_size, cache):
    """A texture loaded once, scaled down (never up) so its longest side is at most max_size pixels."""
    if path not in cache:
        image = bpy.data.images.load(path, check_existing=False)
        image.name = os.path.basename(path)
        width, height = image.size
        if max(width, height) > max_size:
            factor = max_size / float(max(width, height))
            image.scale(max(1, int(round(width * factor))), max(1, int(round(height * factor))))
        cache[path] = image
    return cache[path]


def textured_material(name, role, mhmat_path, textured, images):
    """A Principled material drawing the diffuse texture (and normal map) of a MakeHuman material, with the role the
    runtime reads; alpha parts take the texture alpha. Linear colour data for normal maps."""
    files = mhmat_textures(mhmat_path)
    material = bpy.data.materials.new(name)
    material.use_nodes = True
    nodes = material.node_tree.nodes
    links = material.node_tree.links
    shader = nodes.get("Principled BSDF")
    shader.inputs["Roughness"].default_value = textured["roughness"].get(role, 0.8)
    shader.inputs["Metallic"].default_value = 0.0
    diffuse = nodes.new("ShaderNodeTexImage")
    diffuse.image = texture_image(files["diffuse"], textured["max_size"], images)
    links.new(diffuse.outputs["Color"], shader.inputs["Base Color"])
    if role in ALPHA_PARTS:
        links.new(diffuse.outputs["Alpha"], shader.inputs["Alpha"])
    if files["normal"] is not None and role not in ALPHA_PARTS:
        normal = nodes.new("ShaderNodeTexImage")
        normal.image = texture_image(files["normal"], textured["max_size"], images)
        normal.image.colorspace_settings.name = "Non-Color"
        mapping = nodes.new("ShaderNodeNormalMap")
        links.new(normal.outputs["Color"], mapping.inputs["Color"])
        links.new(mapping.outputs["Normal"], shader.inputs["Normal"])
    material["moto3d_role"] = role
    material["moto3d_texture"] = os.path.basename(files["diffuse"])
    return material


def export_options(path, textured=None):
    """The glTF exporter options of the build, limited to those the running exporter has. A textured build exports UVs
    and its images (JPEG, PNG where alpha is needed)."""
    wanted = {
        "filepath": path, "export_format": "GLB", "use_selection": True, "export_yup": True, "export_apply": False,
        "export_texcoords": False, "export_normals": True, "export_tangents": False, "export_materials": "EXPORT",
        "export_image_format": "NONE", "export_skins": True, "export_influence_nb": 4, "export_all_influences": False,
        "export_def_bones": False, "export_animations": False, "export_morph": False, "export_extras": True,
        "export_cameras": False, "export_lights": False, "export_attributes": False, "export_vertex_color": "NONE",
        "export_rest_position_armature": True, "export_leaf_bone": False,
    }
    if textured is not None:
        wanted.update({"export_texcoords": True, "export_image_format": "JPEG", "export_jpeg_quality": textured["jpeg_quality"],
                       "export_image_quality": textured["jpeg_quality"]})
    known = set(bpy.ops.export_scene.gltf.get_rna_type().properties.keys())
    return {key: value for key, value in wanted.items() if key == "filepath" or key in known}


def sha256(path):
    """sha256 of a file."""
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)
    return digest.hexdigest()


def build(config, character, data_dir, out_dir):
    """Builds, exports and describes one character; returns its rig description."""
    clear_scene()
    character_id = character["id"]
    body = HumanService.create_human(mask_helpers=True, detailed_helpers=True, extra_vertex_groups=True,
                                     feet_on_ground=True, scale=config["scale"], macro_detail_dict=character["macro"])
    load_calibration_targets(body, LocationService.get_mpfb_data("targets"))
    calibration = calibrate(body, config)
    ground(body)
    rig = HumanService.add_builtin_rig(body, config["rig"])
    eyes = HumanService.add_mhclo_asset(os.path.join(data_dir, config["eyes"]), body, asset_type="Eyes",
                                        subdiv_levels=0, material_type="MAKESKIN")
    worn = []
    for item in character["clothes"]:
        worn.append((item["part"], item["mhclo"], HumanService.add_mhclo_asset(
            os.path.join(data_dir, item["mhclo"]), body, asset_type="Clothes", subdiv_levels=0, material_type="MAKESKIN")))
    head = []
    for part, mhclo in sorted(character.get("head", {}).items()):
        head.append((part, mhclo, HumanService.add_mhclo_asset(
            os.path.join(data_dir, mhclo), body, asset_type=HEAD_ASSET_TYPES[part], subdiv_levels=0, material_type="MAKESKIN")))
    meshes = [body, eyes] + [obj for _, _, obj in worn] + [obj for _, _, obj in head]
    for obj in meshes:
        bake_shape_keys(obj)
        drop_modifiers(obj)
        if any(abs(a - b) > 1e-9 for row_a, row_b in zip(obj.matrix_world, rig.matrix_world) for a, b in zip(row_a, row_b)):
            raise SystemExit("mesh %s is not in the frame of the rig" % obj.name)
    remove_hidden_body(body)
    smoothed = {part: smooth_hip_weights(obj, rig) for part, _, obj in worn if part == "clothes"}
    pieces = {part: obj for part, _, obj in worn}
    tucked = tuck_shoes(pieces["shoes"], pieces["clothes"], rig) if "shoes" in pieces and "clothes" in pieces else {}
    sole_fit = fit_soles(rig, meshes, config["convention"])
    hands = split_hands(body, character_id)
    colours = config["materials"]
    textured = config.get("textured")
    cache = {}
    images = {}
    sources = {"body": character.get("skin"), "hand_l": character.get("skin"), "hand_r": character.get("skin"), "eyes": config.get("eye_material")}
    for part, mhclo, _ in worn + head:
        sources[part] = os.path.relpath(mhclo_material(os.path.join(data_dir, mhclo)), data_dir).replace(os.sep, "/")
    parts = [("body", body), ("hand_l", hands["l"]), ("hand_r", hands["r"]), ("eyes", eyes)] + [(part, obj) for part, _, obj in worn] \
        + [(part, obj) for part, _, obj in head]
    for part, obj in parts:
        role = PART_ROLES[part]
        obj.name = obj.data.name = "%s.%s" % (character_id, part)
        obj.data.materials.clear()
        if textured is None:
            obj.data.materials.append(material_for(character_id, role, colours, cache))
        else:
            key = (character_id, role)
            if key not in cache:
                cache[key] = textured_material("%s.%s" % (character_id, role), role, os.path.join(data_dir, sources[part]), textured, images)
            obj.data.materials.append(cache[key])
        obj["moto3d_part"] = part
        obj["moto3d_character"] = character_id
    rig.name = rig.data.name = character_id
    rig["moto3d_rig"] = config["rig"]
    rig["moto3d_character"] = character_id
    bpy.ops.object.select_all(action="DESELECT")
    rig.select_set(True)
    for _, obj in parts:
        obj.select_set(True)
    bpy.context.view_layer.objects.active = rig
    output = character.get("output", character_id)
    glb = os.path.join(out_dir, output + ".glb")
    bpy.ops.export_scene.gltf(**export_options(glb, textured))
    world = rig.matrix_world
    bones = []
    for bone in rig.data.bones:
        bones.append({"name": bone.name, "parent": bone.parent.name if bone.parent else None,
                      "head": to_gltf(world @ bone.head_local), "tail": to_gltf(world @ bone.tail_local)})
    vertices = {}
    for part, obj in parts:
        ys = [round((obj.matrix_world @ vert.co).z, 6) for vert in obj.data.vertices]
        vertices[part] = {"node": obj.name, "role": PART_ROLES[part], "vertices": len(obj.data.vertices),
                          "faces": len(obj.data.polygons), "min_y": min(ys), "max_y": max(ys)}
    top = max(vertices[part]["max_y"] for part in ("body", "eyes"))
    bottom = min(entry["min_y"] for entry in vertices.values())
    ankle = round((world @ rig.data.bones["foot_l"].head_local).z, 6)
    convention_height = (top - ankle) / (1.0 - config["convention"]["ankle_height"])
    extra = {}
    if textured is not None:
        extra = {"materials": "textured", "textures": {part: sources[part] for part, _ in parts if part in sources},
                 "head": dict(sorted(character.get("head", {}).items())), "skin": character.get("skin")}
    return {
        "format": "moto3d-character-rig",
        "version": "1.0.0",
        "id": character_id,
        "asset_version": character["version"],
        "file": output + ".glb",
        **extra,
        "sha256": sha256(glb),
        "units": "m",
        "up": "+Y",
        "forward": "+Z",
        "left": "+X",
        "rig": config["rig"],
        "rest_pose": "bind",
        "height_m": round(convention_height, 6),
        "standing_height_m": round(top - bottom, 6),
        "top_y": top,
        "bottom_y": bottom,
        "ankle_y": ankle,
        "ankle_to_sole_m": round(ankle - bottom, 6),
        "convention": config["convention"],
        "calibration": calibration,
        "sole_fit": round(sole_fit, 6),
        "hip_weights_smoothed": smoothed,
        "shoes_tucked": tucked,
        "bone_map": config["bone_map"],
        "motion": "procedural",
        "clips": [],
        "bones": bones,
        "parts": vertices,
        "macro": character["macro"],
        "sources": {
            "base_mesh": "MPFB %s bundled MakeHuman base mesh hm08 + macro targets (CC0)" % config["tools"]["mpfb"]["version"],
            "rig": "MPFB %s data/rigs/standard/rig.%s.json + weights.%s.json (CC0)" % (config["tools"]["mpfb"]["version"], config["rig"], config["rig"]),
            "eyes": "makehuman_system_assets " + config["eyes"] + " (CC0)",
            "clothes": [item["mhclo"] for item in character["clothes"]],
            "clothes_license": "CC0-1.0 (makehuman_system_assets_cc0.zip)",
        },
    }


def main():
    """Builds every character of the config into the output folder."""
    config_path, data_dir, out_dir = arguments()
    with open(config_path, "r", encoding="utf-8") as handle:
        config = json.load(handle)
    os.makedirs(out_dir, exist_ok=True)
    built = []
    for character in config["characters"]:
        rig = build(config, character, data_dir, out_dir)
        with open(os.path.join(out_dir, character.get("output", character["id"]) + ".rig.json"), "w", encoding="utf-8", newline="\n") as handle:
            json.dump(rig, handle, indent=1, sort_keys=False)
            handle.write("\n")
        built.append({"id": rig["id"], "sha256": rig["sha256"], "height_m": rig["height_m"], "parts": rig["parts"]})
    print("MOTO3D_BUILD " + json.dumps(built))


main()
