<?php

declare(strict_types=1);

namespace SugarCraft\Image\Lang;

/**
 * English translations for sugar-image user-facing error messages.
 */
return [
    // ImageSource
    'image_source.file_not_found'    => 'File not found: {path}',
    'image_source.cannot_read'       => 'Cannot read file: {path}',
    'image_source.unsupported_format'=> 'Unsupported image format: {path}',
    'image_source.unsupported_mime'  => 'Unsupported MIME type: {mime}',
    'image_source.anim_webp'         => 'Animated WebP ({format}) needs chafa or the sugar-video AnimatedWebpDecoder; sugar-image does not decode it',
    'image_source.exotic_format'     => 'Format "{brand}" needs the chafa CLI for a static preview; sugar-image does not decode it',
    'image_source.no_gd'             => 'ext-gd is required but is not available',
    'image_source.temp_failed'       => 'Failed to create temporary file for in-memory image',
    'image_source.url_fetch_failed'  => 'Failed to fetch image from URL: {url}',
    'image_source.url_bad_status'    => 'Unexpected HTTP status {status} while fetching image from URL',
    'image_source.url_http_missing'  => 'Async URL loading requires react/http. Install it with: composer require react/http',
    'image_source.header_crlf'       => 'Request header names and values must not contain CR or LF characters',
    'image_source.url_invalid_scheme'=> 'URL scheme {scheme} is not in the allowed list: {allowed}',
    'image_source.too_large'         => 'Image dimensions {width}×{height} exceed the maximum of {max} pixels',
    'image_source.file_too_large'    => 'Image file is {size} bytes, exceeding the maximum of {max} bytes',
    'image_source.url_too_large'     => 'Image downloaded from {url} exceeds the maximum of {max} bytes',
    'image_source.string_too_large'  => 'Image bytes are {size} bytes, exceeding the maximum of {max} bytes',
    'image_source.redirect_no_location' => 'Redirect response from {url} is missing a Location header',
    'image_source.too_many_redirects'   => 'Too many redirects while fetching image from URL: {url}',
    'image_source.url_host_blocked'     => 'URL host {host} resolves to a blocked private/reserved address ({ip})',
    'image_source.url_host_unresolved'  => 'URL host {host} could not be resolved to an IP address',
    'image_source.rgb_bad_dimensions'   => 'Raw RGB dimensions must be positive, got {width}×{height}',
    'image_source.rgb_size_mismatch'    => 'Raw RGB buffer is {actual} bytes; expected {expected}',
    'image_source.gd_alloc_failed'      => 'GD failed to allocate a raw-RGB image buffer',
    'image_source.gd_load_failed_from_string' => 'GD failed to decode image bytes',
    'image_source.crop_failed'          => 'GD failed to crop the image',
    'image_source.flip_failed'          => 'GD failed to flip the image',
    'image_source.rotate_failed'        => 'GD failed to rotate the image',
    'image_source.gd_create_failed'     => 'GD failed to create an image buffer',
    'image_source.gd_encode_failed'     => 'GD failed to encode the image as {mime}',
    'gd.palette_conversion_failed'      => 'GD failed to convert a palette image to truecolor',

    // DiskCache
    'disk_cache.max_entries'   => 'maxEntries must be >= 1, got {max}',
    'disk_cache.max_bytes'     => 'maxBytes must be >= 1, got {max}',
    'disk_cache.mkdir_failed'  => 'Failed to create cache directory: {dir}',
    'disk_cache.write_failed'  => 'Failed to write cache entry in: {dir}',

    // PixelGrid
    'pixel_grid.alloc_failed'  => 'GD failed to allocate a resize buffer',
    'pixel_grid.decode_failed' => 'GD failed to decode image bytes',

    // Renderer (generic)
    'renderer.invalid_width'  => 'Width must be positive, got {width}',
    'renderer.invalid_height' => 'Height must be positive, got {height}',
    'renderer.gd_load_failed' => 'GD failed to load image',
    'renderer.gd_resize_failed' => 'GD failed to resize the image',
    'renderer.gd_encode_failed' => 'GD failed to re-encode the image as PNG',
    'renderer.gd_unavailable'   => 'ext-gd is unavailable and no raw RGBA buffer was supplied',

    // Codecs (GD-free encoders)
    'codec.raw_rgba_bad_dimensions' => 'Raw RGBA dimensions must be positive, got {width}x{height}',
    'codec.raw_rgba_size_mismatch'  => 'Raw RGBA payload is {actual} bytes; expected {expected} for a {width}x{height} grid',
    'codec.tiff_too_large'          => 'Uncompressed TIFF strip of {bytes} bytes crosses the 32-bit TIFF offset ceiling',
    'renderer.gzcompress_failed' => 'gzcompress() failed — image data could not be compressed',

    // Chafa
    'chafa.command_failed' => 'Chafa command failed: {error}',
    'chafa.not_found'      => 'Chafa command not found. Install with: sudo apt install chafa',
    'chafa.sink_failed'    => 'Failed to create the temporary diagnostics sink file',

    // Sixel
    'sixel.max_colors_out_of_range' => 'maxColors must be 1-256, got {maxColors}',
    'quantizer.quality_out_of_range' => 'quality must be 1-9, got {quality}',
    'quantizer.bits_per_channel_out_of_range' => 'bitsPerCh must be 3-5 (per-channel histogram depth), got {bitsPerCh}',
    'sixel.intensity_out_of_range'  => 'dither intensity must be a finite non-negative number, got {intensity}',
    'sixel.alpha_threshold_out_of_range' => 'alphaThreshold must be 0-127 (GD alpha scale), got {alphaThreshold}',
    'sixel.canvas_too_large'        => 'Sixel canvas {width}×{height} px for a {cols}×{rows}-cell box exceeds the {max}-pixel ceiling',
    'sixel.cell_size_out_of_range'  => 'cell size must be positive, got {cellWidth}×{cellHeight}',
    'sixel.unknown_quirk_bits'      => 'unknown quirk bits: {quirks}',

    // Ascii
    'ascii.empty_ramp'              => 'ascii ramp must contain at least one character',
    'ascii.intensity_out_of_range'  => 'ascii intensity must be between 0.0 and 1.0',

    // Band partitioning (Render\Bands)
    'bands.negative_rows'           => 'band partition needs a non-negative row count, got {totalRows}',
    'bands.unit_below_one'          => 'band unit must be at least one row, got {unit}',
    'bands.max_bands_below_one'     => 'band count ceiling must be at least one, got {maxBands}',

    // Paced async rendering
    'paced.slice_ms'       => 'sliceMs must be >= 1, got {ms}',
    'paced.rows_per_slice' => 'rowsPerSlice must be >= 1, got {rows}',

    // Mosaic
    'mosaic.no_render_width' => 'render() needs a width: pass one, or configure a default cell box with MosaicBuilder::withResize()',
    'mosaic.invalid_render_width' => 'render width must be a positive cell count, got {width}',
    'mosaic.invalid_render_height' => 'render height must be a positive cell count when given, got {height}',

    // tmux passthrough
    'tmux.stream_not_sixel' => 'Band streaming is only available for the Sixel renderer, not {name}',

    // screen passthrough
    'screen.stream_not_sixel' => 'Band streaming is only available for the Sixel renderer, not {name}',

    // Detect query mode
    'detect.stty_not_restored' => 'sugar-image: the terminal settings saved for a capability probe could not be restored; stty sane was applied — re-apply any custom tty settings if this terminal had them',

    // Animation
    'animation.empty'                 => 'Animation requires at least one frame',
    'animation.delay_count_mismatch'  => 'Frame count ({frameCount}) and delay count ({delayCount}) must match',
    'animation.index_out_of_range'    => 'Frame index {index} is out of range for this animation',
    'animation.too_many_frames'       => 'Animation exceeds the maximum of {max} frames (got {count})',
    'animation.frame_too_large'       => 'Animation frame {index} dimensions {width}×{height} exceed the maximum of {max} pixels',
    'animation.too_many_pixels'       => 'Animated image declares {frames} frames of {width}×{height} = {total} pixels, exceeding the maximum of {max}',
    'animation.unsupported_format'    => 'Animated loading supports GIF and APNG, not {format}',
    'animation.gif_frame_count_mismatch' => 'Animated GIF carries {expected} frames but the frame decoder returned {got}; refusing to emit a partial animation',
    'animation.gif_frame_layout_mismatch' => 'Animated GIF frame decoder disagrees with the container on {expected} frame positions; refusing to emit possibly-phantom frames',
    'animation.gif_decode_failed'     => 'Animated GIF could not be decoded: {reason}',
    'animation.gif_too_large_for_flip' => 'Animated GIF {width}×{height} exceeds the {max}-pixel frame-grid limit of the GIF decoder',
    'animation.gif_too_many_cells' => 'Animated GIF of {frames} {width}×{height} frames exceeds the {max}-cell budget of the GIF decoder',

    // APNG (pure-PHP frame walk)
    'apng.no_ihdr'           => 'APNG/PNG stream has no IHDR header',
    'apng.truncated'         => 'APNG stream is truncated or malformed',
    'apng.bad_acTL'          => 'APNG acTL chunk is malformed',
    'apng.bad_fcTL'          => 'APNG fcTL chunk is malformed',
    'apng.no_frames'         => 'APNG declares {frames} frames but none could be decoded',
    'apng.no_frame_data'     => 'APNG frame carries no image data',
    'apng.frame_count_mismatch' => 'APNG declares {declared} frames but carries {collected}',
    'apng.sequence'          => 'APNG frame control/data sequence numbers are out of order',
    'apng.unsupported_bit_depth'  => 'APNG bit depth {depth} is not supported (only 8)',
    'apng.unsupported_color_type' => 'APNG colour type {type} is not supported',
    'apng.unsupported_interlace'  => 'Interlaced (Adam7) APNG is not supported',
    'apng.unsupported_method'     => 'APNG uses an unsupported compression/filter method',
    'apng.unsupported_dispose'    => 'APNG fcTL uses reserved dispose_op {op}',
    'apng.unsupported_blend'      => 'APNG fcTL uses reserved blend_op {op}',
    'apng.no_plte'           => 'APNG uses palette colour type but has no PLTE chunk',
    'apng.bad_plte'          => 'APNG PLTE chunk is malformed ({bytes} bytes)',
    'apng.bad_trns'          => 'PNG tRNS chunk of {bytes} bytes is too long for color type {type}',
    'apng.palette_index_out_of_range' => 'APNG palette index {index} is past the end of a {size}-entry palette',
    'apng.inflate_failed'    => 'APNG frame data could not be inflated',
    'apng.bad_frame_length'  => 'APNG frame inflated to {actual} bytes, expected exactly {expected}',
    'apng.unsupported_filter' => 'APNG scanline filter {type} is not one of 0..4',
    'apng.bad_chunk_type'    => 'APNG chunk type {type} is not four ASCII letters',
    'apng.bad_chunk_crc'     => 'APNG chunk {type} failed its CRC check',
    'apng.no_signature'      => 'Stream is not a PNG/APNG (bad 8-byte signature)',
    'apng.over_memory_limit' => 'APNG needs {bytes} bytes of RGBA canvas, more than memory_limit {limit} leaves free',
    'apng.unsupported_dimensions' => 'APNG logical screen {width}x{height} is outside the supported 1..{max} range',

    // PNG verify (PngPixels::verify — a whole-stream check, no pixels built)
    'png.bad_ihdr'           => 'PNG IHDR chunk is malformed',
    'png.bad_bit_depth'      => 'PNG bit depth {depth} is not valid for color type {type}',
    'png.bad_dimensions'     => 'PNG dimensions {width}x{height} are outside the 1..2147483647 range',
    'png.duplicate_chunk'    => 'PNG carries a second {type} chunk',
    'png.chunk_out_of_order' => 'PNG chunk {type} is out of place',
    'png.idat_not_consecutive' => 'PNG image data (IDAT) is split by another chunk',
    'png.no_idat'            => 'PNG carries no image data (IDAT)',
    'png.bad_idat_length'    => 'PNG image data inflated to {actual} bytes, expected exactly {expected}',
    'png.verify_interrupted' => 'PNG verify was interrupted by a signal before its image data was fully read',
    'png.missing_iend'       => 'PNG stream ends without an IEND chunk',
    'png.unknown_critical'   => 'PNG carries an unknown critical chunk {type}',
    'png.no_plte'            => 'PNG uses the palette color type but has no PLTE chunk before its image data',
    'png.plte_forbidden'     => 'PNG color type {type} must not carry a PLTE chunk',
    'png.bad_filter'         => 'PNG scanline filter {type} is not one of 0..4',
    'png.scanlines_too_large' => 'PNG image data would inflate to {bytes} bytes, over the {max}-byte ceiling',
    'png.too_many_scanlines' => 'PNG image data declares {rows} scanlines, over the {max}-scanline ceiling',
];
